<?php

namespace App\Services\AdServices;

use App\Models\Admin\Ad;
use App\Models\Admin\AdAdGroup;
use App\Models\Admin\AdBuilderRun;
use App\Models\Admin\AdCampaign;
use App\Models\Admin\AdCreative;
use App\Models\MediaAsset;
use App\Support\Ads\PinterestApi;
use App\Support\Ads\PinterestApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Pinterest campaign builder (ads/pinterest/campaigns/create): campaign (new
 * or existing) -> ad group with targeting -> Pin (an existing Pin, or a new
 * image Pin on one of the ad account's boards) -> ad, through Pinterest
 * API v5.
 *
 * - Lookups (ad account, campaigns, boards, Pins, audiences, countries,
 *   languages and interests) are read live from Pinterest.
 * - Everything is created PAUSED and only switched on once the whole chain
 *   exists, so a half-finished submission never spends.
 * - submit() is idempotent per key (AdBuilderRun, platform "pinterest"):
 *   each Pinterest object is recorded the moment it exists, so a retry
 *   continues from the failed step instead of creating duplicates.
 * - Objectives offered: Awareness (billed per impression), Consideration
 *   (billed per click) and Video views (billed per 50% MRC view, automatic
 *   bidding only). Conversion, catalog-sales and lead objectives need a
 *   Pinterest tag, catalog or lead form, so they are not offered here.
 */
class PinterestCampaignBuilder
{
    /** objective_type => billable event, bid strategies allowed, Pin types allowed. */
    public const OBJECTIVES = [
        'AWARENESS' => ['billable_event' => 'IMPRESSION', 'bid_strategies' => ['AUTOMATIC_BID', 'MAX_BID'], 'pin_types' => ['image', 'video']],
        'CONSIDERATION' => ['billable_event' => 'CLICKTHROUGH', 'bid_strategies' => ['AUTOMATIC_BID', 'MAX_BID'], 'pin_types' => ['image', 'video']],
        'VIDEO_COMPLETION' => ['billable_event' => 'VIDEO_V_50_MRC', 'bid_strategies' => ['AUTOMATIC_BID'], 'pin_types' => ['video']],
    ];

    public const PLACEMENTS = ['ALL', 'BROWSE', 'SEARCH'];

    public const GENDERS = ['female', 'male', 'unknown'];

    public const APPTYPES = ['iphone', 'ipad', 'android_mobile', 'android_tablet', 'web', 'web_mobile'];

    /** MINIMUM_AGE "18".."65", MAXIMUM_AGE "18".."65" or "65+". */
    public const MIN_AGE = 18;

    public const MAX_AGE = 65;

    /** Lookup types the builder reads from GET resources/targeting/{type}. */
    public const OPTION_TYPES = ['LOCALE' => 'locales', 'INTEREST' => 'interests'];

    public const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    private array $memo = [];

    public function __construct(private PinterestApi $api)
    {
    }

    public static function forUser(int $userId): ?self
    {
        $api = PinterestApi::forUser($userId);

        return $api ? new self($api) : null;
    }

    public function api(): PinterestApi
    {
        return $this->api;
    }

    // ------------------------------------------------------------------
    // Lookups
    // ------------------------------------------------------------------

    public function bootstrap(): array
    {
        $info = $this->info();
        $roles = $info['permissions'] ?? $this->api->account->metadata['permissions'] ?? null;

        return [
            'account' => [
                'id' => $this->api->adAccountId(),
                'local_id' => $this->api->account->id,
                'name' => $info['name'] ?? $this->api->account->name,
                'currency' => $info['currency'] ?? $this->api->account->metadata['currency'] ?? 'USD',
                'country' => $info['country'] ?? $this->api->account->metadata['country'] ?? null,
                'timezone' => $this->timezone(),
                'can_write' => ! is_array($roles) || ! $roles || (bool) array_intersect(CampaignsPageService::PINTEREST_WRITE_ROLES, $roles),
            ],
            'objectives' => self::OBJECTIVES,
            'options' => [
                'placements' => self::PLACEMENTS,
                'genders' => self::GENDERS,
                'apptypes' => self::APPTYPES,
                'min_age' => self::MIN_AGE,
                'max_age' => self::MAX_AGE,
                'max_image_mb' => self::MAX_IMAGE_BYTES / 1048576,
            ],
        ];
    }

    /** GET ad_accounts/{id}: name, currency, country, time zone, the user's roles. */
    private function info(): array
    {
        return $this->memo['info'] ??= Cache::remember($this->cacheKey('info'), 600, fn () => $this->api->get('ad_accounts/' . $this->api->adAccountId()));
    }

    /** The ad account's ACTIVE and PAUSED campaigns. */
    public function campaigns(): array
    {
        return $this->memo['campaigns'] ??= collect($this->api->all('ad_accounts/' . $this->api->adAccountId() . '/campaigns', ['entity_statuses' => ['ACTIVE', 'PAUSED']], 5))
            ->map(fn ($c) => [
                'id' => (string) $c['id'],
                'name' => $c['name'] ?? (string) $c['id'],
                'objective' => $c['objective_type'] ?? null,
                'status' => $c['status'] ?? null,
                'cbo' => (bool) ($c['is_campaign_budget_optimization'] ?? false),
                'daily_cap' => ! empty($c['daily_spend_cap']) ? $c['daily_spend_cap'] / 1e6 : null,
                'lifetime_cap' => ! empty($c['lifetime_spend_cap']) ? $c['lifetime_spend_cap'] / 1e6 : null,
                'end_time' => $c['end_time'] ?? null,
                'supported' => isset(self::OBJECTIVES[$c['objective_type'] ?? '']),
            ])->values()->all();
    }

    /** Boards the ad account's profile can Pin to. */
    public function boards(): array
    {
        return $this->memo['boards'] ??= Cache::remember($this->cacheKey('boards'), 300, fn () => collect($this->api->all('boards', ['ad_account_id' => $this->api->adAccountId(), 'privacy' => 'PUBLIC_AND_SECRET'], 5))
            ->map(fn ($b) => ['id' => (string) $b['id'], 'name' => $b['name'] ?? (string) $b['id'], 'privacy' => $b['privacy'] ?? null, 'pin_count' => $b['pin_count'] ?? null])
            ->values()->all());
    }

    /** The profile's Pins, newest first (one page of up to 100), with their media type. */
    public function pins(): array
    {
        return $this->memo['pins'] ??= Cache::remember($this->cacheKey('pins'), 120, function () {
            $body = $this->api->get('pins', ['ad_account_id' => $this->api->adAccountId(), 'page_size' => 100]);

            return collect($body['items'] ?? [])->filter(fn ($p) => ! empty($p['id']))->map(fn ($p) => [
                'id' => (string) $p['id'],
                'title' => $p['title'] ?? null,
                'description' => isset($p['description']) ? mb_substr((string) $p['description'], 0, 140) : null,
                'link' => $p['link'] ?? null,
                'board_id' => $p['board_id'] ?? null,
                'type' => $this->pinType($p),
                'image' => $this->pinImage($p),
            ])->values()->all();
        });
    }

    /** Audiences of the ad account; only READY ones can be targeted. */
    public function audiences(): array
    {
        return $this->memo['audiences'] ??= collect($this->api->all('ad_accounts/' . $this->api->adAccountId() . '/audiences', [], 5))
            ->map(fn ($a) => [
                'id' => (string) $a['id'],
                'name' => $a['name'] ?? (string) $a['id'],
                'type' => $a['audience_type'] ?? null,
                'size' => $a['size'] ?? null,
                'status' => $a['status'] ?? null,
                'usable' => in_array($a['status'] ?? 'READY', ['READY', 'ELIGIBLE'], true),
            ])->values()->all();
    }

    /** Countries where this ad account can advertise. */
    public function countries(): array
    {
        return Cache::remember('pinterest_ads:countries:v1', 86400, fn () => collect($this->api->get('resources/ad_account_countries')['items'] ?? [])
            ->filter(fn ($c) => ! empty($c['code']))
            ->map(fn ($c) => ['id' => (string) $c['code'], 'name' => $c['name'] ?? (string) $c['code']])
            ->sortBy('name')->values()->all());
    }

    /** Languages or interests (GET resources/targeting/{type}). */
    public function optionList(string $type): array
    {
        abort_unless(isset(self::OPTION_TYPES[$type]), 404);

        return Cache::remember('pinterest_ads:targeting:v1:' . $type, 86400, function () use ($type) {
            $body = $this->api->get('resources/targeting/' . $type, ['ad_account_id' => $this->api->adAccountId()]);
            $rows = array_is_list($body) ? $body : ($body['items'] ?? []);

            return collect($rows)->map(function ($o) {
                if (! is_array($o)) {
                    return null;
                }
                $id = $o['id'] ?? $o['code'] ?? $o['key'] ?? $o['value'] ?? null;
                if ($id === null || $id === '') {
                    return null;
                }

                return ['id' => (string) $id, 'name' => (string) ($o['name'] ?? $o['label'] ?? $o['value'] ?? $id)];
            })->filter()->unique('id')->sortBy('name')->values()->all();
        });
    }

    private function cacheKey(string $name): string
    {
        return 'pinterest_builder:' . $this->api->account->id . ':' . $name;
    }

    private function pinType(array $pin): string
    {
        $media = strtolower((string) ($pin['media']['media_type'] ?? ''));
        $creative = strtoupper((string) ($pin['creative_type'] ?? ''));

        return match (true) {
            str_contains($media, 'video') || in_array($creative, ['VIDEO', 'MAX_VIDEO'], true) => 'video',
            $media === 'multiple_images' || $creative === 'CAROUSEL' => 'carousel',
            default => 'image',
        };
    }

    private function pinImage(array $pin): ?string
    {
        $images = $pin['media']['images'] ?? $pin['media']['items'][0]['images'] ?? null;
        if (is_array($images)) {
            foreach (['400x300', '600x', '236x', '150x150', '1200x'] as $size) {
                if (! empty($images[$size]['url'])) {
                    return $images[$size]['url'];
                }
            }
        }

        return $pin['media']['cover_image_url'] ?? null;
    }

    // ------------------------------------------------------------------
    // Payloads
    // ------------------------------------------------------------------

    /** targeting_spec from the builder's targeting block. */
    public function targetingSpec(array $t): array
    {
        $spec = [
            'LOCATION' => array_values(array_unique(array_map('strtoupper', $t['countries'] ?? []))),
            'GENDER' => array_values(array_intersect(self::GENDERS, $t['genders'] ?? [])),
            'LOCALE' => array_values(array_unique($t['locales'] ?? [])),
            'INTEREST' => array_values(array_unique(array_map('strval', $t['interests'] ?? []))),
            'APPTYPE' => array_values(array_intersect(self::APPTYPES, $t['apptypes'] ?? [])),
            'AUDIENCE_INCLUDE' => array_values(array_unique(array_map('strval', $t['audiences'] ?? []))),
            'AUDIENCE_EXCLUDE' => array_values(array_unique(array_map('strval', $t['excluded_audiences'] ?? []))),
        ];

        $min = isset($t['min_age']) && $t['min_age'] !== '' ? (int) $t['min_age'] : null;
        $max = isset($t['max_age']) && $t['max_age'] !== '' ? (int) $t['max_age'] : null;
        // Both or neither; the full range (18 to 65+) is the same as no age targeting.
        if (! (($min ?? self::MIN_AGE) <= self::MIN_AGE && ($max === null || $max >= self::MAX_AGE))) {
            $spec['MINIMUM_AGE'] = [(string) ($min ?? self::MIN_AGE)];
            $spec['MAXIMUM_AGE'] = [$max === null || $max >= self::MAX_AGE ? '65+' : (string) $max];
        }

        // All genders selected = no gender targeting.
        if (count($spec['GENDER']) === count(self::GENDERS)) {
            $spec['GENDER'] = [];
        }

        return array_filter($spec, fn ($v) => $v !== []);
    }

    public function campaignParams(array $input): array
    {
        $c = $input['campaign'];
        $cbo = ($c['budget_mode'] ?? 'campaign') === 'campaign';
        $lifetime = ($c['budget_type'] ?? 'daily') === 'lifetime';

        return array_filter([
            'ad_account_id' => $this->api->adAccountId(),
            'name' => mb_substr(($c['name'] ?? null) ?: __('pinterest_builder.objectives.' . $input['objective'] . '.label') . ' - ' . now()->format('Y-m-d'), 0, 255),
            'objective_type' => $input['objective'],
            // Switched on at the very end, once the whole chain exists.
            'status' => 'PAUSED',
            'is_campaign_budget_optimization' => $cbo,
            'daily_spend_cap' => $cbo && ! $lifetime ? $this->micro($c['budget'] ?? null) : null,
            'lifetime_spend_cap' => $cbo && $lifetime ? $this->micro($c['budget'] ?? null) : null,
            'start_time' => $this->unix($c['start_time'] ?? null),
            'end_time' => $this->unix($c['end_time'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function adGroupParams(array $input, string $campaignId, bool $cbo): array
    {
        $g = $input['adgroup'];
        $objective = $input['objective'];
        $bidStrategy = $g['bid_strategy'] ?? 'AUTOMATIC_BID';
        $lifetime = ($g['budget_type'] ?? 'daily') === 'lifetime';

        return array_filter([
            'name' => mb_substr(($g['name'] ?? null) ?: __('pinterest_builder.adgroup.default_name') . ' - ' . now()->format('Y-m-d'), 0, 255),
            'campaign_id' => $campaignId,
            'status' => 'PAUSED',
            'billable_event' => self::OBJECTIVES[$objective]['billable_event'],
            'budget_type' => $cbo ? 'CBO_ADGROUP' : ($lifetime ? 'LIFETIME' : 'DAILY'),
            'budget_in_micro_currency' => $cbo ? null : $this->micro($g['budget'] ?? null),
            'bid_strategy_type' => $bidStrategy,
            'bid_in_micro_currency' => $bidStrategy === 'MAX_BID' ? $this->micro($g['bid_amount'] ?? null) : null,
            'targeting_spec' => $this->targetingSpec($g['targeting'] ?? []),
            'auto_targeting_enabled' => (bool) ($g['auto_targeting'] ?? true),
            'placement_group' => in_array($g['placement'] ?? 'ALL', self::PLACEMENTS, true) ? ($g['placement'] ?? 'ALL') : 'ALL',
            // Campaign budget optimization allows standard pacing only.
            'pacing_delivery_type' => ! $cbo && ($g['pacing'] ?? 'STANDARD') === 'ACCELERATED' ? 'ACCELERATED' : 'STANDARD',
            'start_time' => $this->unix($g['start_time'] ?? null),
            'end_time' => $this->unix($g['end_time'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ------------------------------------------------------------------
    // Submit
    // ------------------------------------------------------------------

    public function submit(array $input, string $key): array
    {
        $userId = (int) $this->api->account->user_id;
        $hash = hash('sha256', json_encode($input));

        $lock = Cache::lock("ad-builder:{$userId}:{$key}", 900);
        if (! $lock->get()) {
            return ['success' => false, 'status' => 409, 'message' => __('pinterest_builder.server.in_progress')];
        }

        try {
            $run = AdBuilderRun::firstOrCreate(
                ['user_id' => $userId, 'idempotency_key' => $key],
                ['social_account_id' => $this->api->account->id, 'platform' => 'pinterest', 'payload_hash' => $hash, 'status' => 'running', 'results' => []]
            );

            if ($run->platform !== 'pinterest' || (int) $run->social_account_id !== (int) $this->api->account->id) {
                return ['success' => false, 'status' => 409, 'message' => __('pinterest_builder.server.key_reused')];
            }
            if ($run->status === 'completed') {
                return $this->completedResponse($run, true);
            }
            $run->forceFill(['payload_hash' => $hash, 'status' => 'running', 'failed_step' => null, 'error' => null])->save();
            $step = 'validation';

            try {
                $refs = $this->validateSelection($input);
                $step = 'campaign';
                $campaign = $this->campaignStep($run, $input, $refs);
                $step = 'adgroup';
                $group = $this->adGroupStep($run, $input, $campaign);
                $step = 'pin';
                $pinId = $this->pinStep($run, $input, $refs);
                $step = 'ad';
                $this->adStep($run, $input, $campaign, $group, $pinId, $refs);
                $step = 'activate';
                $this->activateStep($run, $input, $campaign, $group);
            } catch (PinterestApiException|\InvalidArgumentException $e) {
                $run->forceFill(['status' => 'failed', 'failed_step' => $step, 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                Log::warning('Pinterest campaign builder step failed.', ['run' => $run->id, 'step' => $step, 'error' => $e->getMessage(), 'code' => $e instanceof PinterestApiException ? $e->errorCode : null]);

                return ['success' => false, 'status' => 422, 'step' => $step, 'message' => $e->getMessage(), 'created' => $this->createdSummary($run), 'retryable' => true, 'reconnect' => $e instanceof PinterestApiException && $e->isAuthError()];
            } catch (\Throwable $e) {
                $run->forceFill(['status' => 'failed', 'failed_step' => $step, 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                report($e);

                return ['success' => false, 'status' => 500, 'step' => $step, 'message' => __('pinterest_builder.server.internal_error', ['ref' => $run->id]), 'created' => $this->createdSummary($run), 'retryable' => true];
            }

            $run->forceFill(['status' => 'completed'])->save();

            return $this->completedResponse($run, false);
        } finally {
            $lock->release();
        }
    }

    private function completedResponse(AdBuilderRun $run, bool $replayed): array
    {
        return [
            'success' => true,
            'replayed' => $replayed,
            'message' => $replayed ? __('pinterest_builder.server.replayed') : __('pinterest_builder.server.created'),
            'created' => $this->createdSummary($run),
            'campaign_local_id' => $run->result('campaign.local'),
            'status' => $run->result('activate.status', 'PAUSED'),
        ];
    }

    private function createdSummary(AdBuilderRun $run): array
    {
        return array_values(array_filter([
            $run->result('campaign.remote') ? ['type' => 'campaign', 'id' => $run->result('campaign.remote'), 'reused' => (bool) $run->result('campaign.reused')] : null,
            $run->result('adgroup.remote') ? ['type' => 'adgroup', 'id' => $run->result('adgroup.remote'), 'reused' => false] : null,
            $run->result('pin.id') ? ['type' => 'pin', 'id' => $run->result('pin.id'), 'reused' => (bool) $run->result('pin.reused')] : null,
            $run->result('ad.remote') ? ['type' => 'ad', 'id' => $run->result('ad.remote'), 'reused' => false] : null,
        ]));
    }

    /**
     * Everything referenced must belong to this ad account (campaign, board,
     * Pin, audiences, gallery image), and Pinterest's rules that would
     * otherwise only fail on a later call are checked up front.
     */
    private function validateSelection(array $input): array
    {
        $objective = $input['objective'];
        $rules = self::OBJECTIVES[$objective] ?? null;
        if (! $rules) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.objective'));
        }
        if (! $this->bootstrap()['account']['can_write']) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.read_only'));
        }

        $c = $input['campaign'];
        $g = $input['adgroup'];
        $refs = ['campaign' => null, 'pin' => null, 'image' => null, 'cbo' => ($c['budget_mode'] ?? 'campaign') === 'campaign'];

        if (($c['mode'] ?? 'new') === 'existing') {
            $existing = collect($this->campaigns())->firstWhere('id', (string) ($c['id'] ?? ''));
            if (! $existing) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.campaign_not_owned'));
            }
            if ($existing['objective'] !== $objective) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.campaign_objective', ['objective' => $existing['objective'] ?? '-']));
            }
            $refs['campaign'] = $existing;
            $refs['cbo'] = $existing['cbo'];
        } elseif ($refs['cbo'] && ($c['budget_type'] ?? 'daily') === 'lifetime' && empty($c['end_time'])) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.lifetime_needs_end'));
        }

        if (! $refs['cbo']) {
            if (empty($g['budget'])) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.adgroup_budget'));
            }
            if (($g['budget_type'] ?? 'daily') === 'lifetime' && empty($g['end_time']) && empty($c['end_time'])) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.lifetime_needs_end'));
            }
        }
        if (! in_array($g['bid_strategy'] ?? 'AUTOMATIC_BID', $rules['bid_strategies'], true)) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.bid_strategy'));
        }
        if (($g['bid_strategy'] ?? 'AUTOMATIC_BID') === 'MAX_BID' && empty($g['bid_amount'])) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.bid_required'));
        }

        $t = $g['targeting'] ?? [];
        if (empty($t['countries'])) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.country_required'));
        }
        if (! empty($t['min_age']) && ! empty($t['max_age']) && (int) $t['max_age'] < (int) $t['min_age']) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.age_range'));
        }
        $segmentIds = array_merge($t['audiences'] ?? [], $t['excluded_audiences'] ?? []);
        if ($segmentIds) {
            $usable = collect($this->audiences())->where('usable', true)->pluck('id');
            foreach ($segmentIds as $id) {
                if (! $usable->contains((string) $id)) {
                    throw new \InvalidArgumentException(__('pinterest_builder.server.audience_not_owned'));
                }
            }
        }

        $ad = $input['ad'];
        if (($ad['source'] ?? 'existing') === 'existing') {
            $pin = collect($this->pins())->firstWhere('id', (string) ($ad['pin_id'] ?? ''));
            if (! $pin) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.pin_not_owned'));
            }
            if (! in_array($pin['type'], $rules['pin_types'], true)) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.pin_type', ['type' => $pin['type']]));
            }
            $refs['pin'] = $pin;
        } else {
            if (! in_array('image', $rules['pin_types'], true)) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.needs_video_pin'));
            }
            if (! collect($this->boards())->contains('id', (string) ($ad['board_id'] ?? ''))) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.board_not_owned'));
            }
            $asset = MediaAsset::ownedBy((int) $this->api->account->user_id)->find((int) ($ad['media_id'] ?? 0));
            if (! $asset || $asset->type !== 'image') {
                throw new \InvalidArgumentException(__('pinterest_builder.server.media_not_owned'));
            }
            if ((int) $asset->size > self::MAX_IMAGE_BYTES) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.image_too_large', ['mb' => self::MAX_IMAGE_BYTES / 1048576]));
            }
            if (empty($ad['link'])) {
                throw new \InvalidArgumentException(__('pinterest_builder.server.link_required'));
            }
            $refs['image'] = $asset;
        }

        return $refs;
    }

    // ---- campaign -----------------------------------------------------

    private function campaignStep(AdBuilderRun $run, array $input, array $refs): array
    {
        if ($remote = $run->result('campaign.remote')) {
            return ['remote' => $remote, 'local' => $run->result('campaign.local'), 'reused' => (bool) $run->result('campaign.reused'), 'cbo' => (bool) $run->result('campaign.cbo')];
        }

        if ($existing = $refs['campaign']) {
            $local = AdCampaign::firstOrCreate(
                ['ad_campaign_id' => $existing['id'], 'platform' => 'pinterest'],
                ['user_id' => $run->user_id, 'social_account_id' => $this->api->account->id, 'name' => $existing['name'], 'objective' => $existing['objective'],
                    'budget_mode' => $existing['lifetime_cap'] ? 'total' : ($existing['daily_cap'] ? 'daily' : null), 'budget' => $existing['lifetime_cap'],
                    'daily_budget' => $existing['daily_cap'], 'status' => $existing['status'] === 'ACTIVE']
            );
            $run->remember('campaign', ['remote' => $existing['id'], 'local' => $local->id, 'reused' => true, 'cbo' => $existing['cbo']]);

            return ['remote' => $existing['id'], 'local' => $local->id, 'reused' => true, 'cbo' => $existing['cbo']];
        }

        $params = $this->campaignParams($input);
        $data = PinterestApi::firstItem($this->api->post('ad_accounts/' . $this->api->adAccountId() . '/campaigns', [$params]), 'campaign');
        $id = (string) $data['id'];
        $cbo = (bool) $params['is_campaign_budget_optimization'];
        $run->remember('campaign', ['remote' => $id, 'reused' => false, 'cbo' => $cbo]);

        $c = $input['campaign'];
        $lifetime = ($c['budget_type'] ?? 'daily') === 'lifetime';
        $local = AdCampaign::updateOrCreate(['ad_campaign_id' => $id, 'platform' => 'pinterest'], [
            'user_id' => $run->user_id, 'social_account_id' => $this->api->account->id, 'name' => $params['name'], 'objective' => $input['objective'],
            'budget_mode' => $cbo ? ($lifetime ? 'total' : 'daily') : null,
            'budget' => $cbo && $lifetime ? ($c['budget'] ?? null) : null,
            'daily_budget' => $cbo && ! $lifetime ? ($c['budget'] ?? null) : null,
            'bidding_strategy' => $input['adgroup']['bid_strategy'] ?? 'AUTOMATIC_BID',
            'start_time' => isset($params['start_time']) ? Carbon::createFromTimestamp($params['start_time']) : now(),
            'end_time' => isset($params['end_time']) ? Carbon::createFromTimestamp($params['end_time']) : null,
            'status' => false,
        ]);
        $run->remember('campaign.local', $local->id);

        return ['remote' => $id, 'local' => $local->id, 'reused' => false, 'cbo' => $cbo];
    }

    // ---- ad group -----------------------------------------------------

    private function adGroupStep(AdBuilderRun $run, array $input, array $campaign): array
    {
        if ($remote = $run->result('adgroup.remote')) {
            return ['remote' => $remote, 'local' => $run->result('adgroup.local')];
        }

        $params = $this->adGroupParams($input, $campaign['remote'], $campaign['cbo']);
        $data = PinterestApi::firstItem($this->api->post('ad_accounts/' . $this->api->adAccountId() . '/ad_groups', [$params]), 'ad group');
        $id = (string) $data['id'];
        $run->remember('adgroup', ['remote' => $id]);

        $g = $input['adgroup'];
        $t = $g['targeting'] ?? [];
        $local = AdAdGroup::updateOrCreate(['ad_adgroup_id' => $id, 'platform' => 'pinterest'], [
            'user_id' => $run->user_id,
            'social_account_id' => $this->api->account->id,
            'ad_campaign_id' => $campaign['local'],
            'name' => $params['name'],
            'objective' => $input['objective'],
            'placement_type' => $params['placement_group'],
            'optimization_goal' => $params['billable_event'],
            'bid_strategy' => $params['bid_strategy_type'],
            'bid_type' => $params['bid_strategy_type'],
            'bid_price' => $params['bid_strategy_type'] === 'MAX_BID' ? ($g['bid_amount'] ?? null) : null,
            'billing_event' => $params['billable_event'],
            'budget_mode' => $campaign['cbo'] ? null : (($g['budget_type'] ?? 'daily') === 'lifetime' ? 'total' : 'daily'),
            'budget' => $campaign['cbo'] ? null : ($g['budget'] ?? null),
            'schedule_start_time' => isset($params['start_time']) ? Carbon::createFromTimestamp($params['start_time']) : null,
            'schedule_end_time' => isset($params['end_time']) ? Carbon::createFromTimestamp($params['end_time']) : null,
            'pacing' => $params['pacing_delivery_type'],
            'location_ids' => json_encode($t['countries'] ?? []),
            'languages' => json_encode($t['locales'] ?? []),
            'gender' => implode(',', $params['targeting_spec']['GENDER'] ?? []) ?: 'all',
            'age_groups' => json_encode(array_filter(['min' => $t['min_age'] ?? null, 'max' => $t['max_age'] ?? null])),
            'operating_systems' => json_encode($t['apptypes'] ?? []),
            'targeting_criteria' => json_encode(['spec' => $params['targeting_spec'], 'local' => $t]),
            'status' => false,
        ]);
        $run->remember('adgroup.local', $local->id);

        return ['remote' => $id, 'local' => $local->id];
    }

    // ---- Pin ----------------------------------------------------------

    private function pinStep(AdBuilderRun $run, array $input, array $refs): string
    {
        if ($id = $run->result('pin.id')) {
            return (string) $id;
        }
        if ($refs['pin']) {
            $run->remember('pin', ['id' => $refs['pin']['id'], 'reused' => true, 'type' => $refs['pin']['type']]);

            return $refs['pin']['id'];
        }

        $ad = $input['ad'];
        $created = $this->api->post('pins', array_filter([
            'board_id' => (string) $ad['board_id'],
            'title' => isset($ad['title']) ? mb_substr((string) $ad['title'], 0, 100) : null,
            'description' => isset($ad['description']) ? mb_substr((string) $ad['description'], 0, 800) : null,
            'link' => mb_substr((string) $ad['link'], 0, 2048),
            'alt_text' => isset($ad['alt_text']) ? mb_substr((string) $ad['alt_text'], 0, 500) : null,
            'media_source' => $this->imageSource($refs['image']),
        ], fn ($v) => $v !== null && $v !== ''), ['ad_account_id' => $this->api->adAccountId()]);
        $id = (string) ($created['id'] ?? '');
        if ($id === '') {
            throw new PinterestApiException(__('pinterest_builder.server.no_id', ['object' => 'Pin']));
        }
        $run->remember('pin', ['id' => $id, 'reused' => false, 'type' => 'image']);
        Cache::forget($this->cacheKey('pins'));

        return $id;
    }

    /**
     * A gallery image as a Pin media source: JPEG / PNG bytes are sent
     * (works from any server); other formats by their public https URL.
     */
    private function imageSource(MediaAsset $asset): array
    {
        $mime = strtolower((string) $asset->mime_type);
        if (in_array($mime, ['image/jpeg', 'image/jpg', 'image/png'], true)) {
            return ['source_type' => 'image_base64', 'content_type' => $mime === 'image/png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode($this->bytes($asset))];
        }
        if (is_string($asset->url) && str_starts_with($asset->url, 'https://')) {
            return ['source_type' => 'image_url', 'url' => $asset->url];
        }

        throw new \InvalidArgumentException(__('pinterest_builder.server.image_format'));
    }

    private function bytes(MediaAsset $asset): string
    {
        try {
            if ($asset->disk && $asset->path && Storage::disk($asset->disk)->exists($asset->path)) {
                return Storage::disk($asset->disk)->get($asset->path);
            }
        } catch (\Throwable) {
            // fall back to the URL
        }
        $response = Http::timeout(120)->get($asset->url);
        if (! $response->successful()) {
            throw new \InvalidArgumentException(__('pinterest_builder.server.unreadable', ['name' => $asset->original_name]));
        }

        return $response->body();
    }

    // ---- ad -----------------------------------------------------------

    private function adStep(AdBuilderRun $run, array $input, array $campaign, array $group, string $pinId, array $refs): void
    {
        if ($run->result('ad.remote')) {
            return;
        }

        $ad = $input['ad'];
        $type = ($run->result('pin.type') ?? $refs['pin']['type'] ?? 'image') === 'video' ? 'VIDEO' : 'REGULAR';
        $name = mb_substr(($ad['name'] ?? null) ?: (($ad['title'] ?? null) ?: ($refs['pin']['title'] ?? 'Pin')) . ' - ' . now()->format('Y-m-d'), 0, 255);
        $data = PinterestApi::firstItem($this->api->post('ad_accounts/' . $this->api->adAccountId() . '/ads', [array_filter([
            'ad_group_id' => $group['remote'],
            'creative_type' => $type,
            'pin_id' => $pinId,
            'name' => $name,
            'status' => 'PAUSED',
            'destination_url' => ($ad['source'] ?? 'existing') === 'existing' ? ($ad['link'] ?? null) : null,
        ], fn ($v) => $v !== null && $v !== '')]), 'ad');
        $id = (string) $data['id'];
        $run->remember('ad', ['remote' => $id]);

        $creative = AdCreative::updateOrCreate(['ad_creative_id' => $pinId, 'platform' => 'pinterest', 'ad_adgroup_id' => $group['local']], [
            'user_id' => $run->user_id, 'social_account_id' => $this->api->account->id, 'ad_campaign_id' => $campaign['local'],
            'name' => $name, 'type' => $type, 'ad_format' => $type === 'VIDEO' ? 'VIDEO' : 'IMAGE',
            'headline' => $ad['title'] ?? $refs['pin']['title'] ?? null,
            'message' => $ad['description'] ?? $refs['pin']['description'] ?? null,
            'url' => $ad['link'] ?? $refs['pin']['link'] ?? null,
        ]);
        Ad::updateOrCreate(['ad_id' => $id, 'platform' => 'pinterest'], [
            'user_id' => $run->user_id, 'social_account_id' => $this->api->account->id, 'ad_campaign_id' => $campaign['local'],
            'ad_adgroup_id' => $group['local'], 'ad_creative_id' => $creative->id, 'name' => $name, 'type' => $type, 'status' => false,
        ]);
    }

    /** Launch: ad -> ad group -> (new) campaign, each switched on with a PATCH. */
    private function activateStep(AdBuilderRun $run, array $input, array $campaign, array $group): void
    {
        $status = ($input['status'] ?? 'PAUSED') === 'ACTIVE' ? 'ACTIVE' : 'PAUSED';
        $account = 'ad_accounts/' . $this->api->adAccountId();

        if ($status === 'ACTIVE') {
            if (! $run->result('activate.ad')) {
                PinterestApi::firstItem($this->api->patch($account . '/ads', [['id' => $run->result('ad.remote'), 'status' => 'ACTIVE']]), 'ad');
                $run->remember('activate.ad', true);
            }
            if (! $run->result('activate.adgroup')) {
                PinterestApi::firstItem($this->api->patch($account . '/ad_groups', [['id' => $group['remote'], 'status' => 'ACTIVE']]), 'ad group');
                $run->remember('activate.adgroup', true);
            }
            if (! $campaign['reused'] && ! $run->result('activate.campaign')) {
                PinterestApi::firstItem($this->api->patch($account . '/campaigns', [['id' => $campaign['remote'], 'status' => 'ACTIVE']]), 'campaign');
                $run->remember('activate.campaign', true);
            }
            AdAdGroup::whereKey($group['local'])->update(['status' => true]);
            if (! $campaign['reused']) {
                AdCampaign::whereKey($campaign['local'])->update(['status' => true]);
            }
            Ad::where('platform', 'pinterest')->where('ad_id', $run->result('ad.remote'))->update(['status' => true]);
        }

        $run->remember('activate.status', $status);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** The ad account's time zone (Pinterest reports it on GET ad_accounts/{id}). */
    private function timezone(): string
    {
        $tz = $this->info()['time_zone'] ?? $this->api->account->adDetails?->timezone ?? 'UTC';

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC';
    }

    private function micro($amount): ?int
    {
        return $amount === null || $amount === '' ? null : (int) round(((float) $amount) * 1_000_000);
    }

    /** A datetime-local value in the ad account's time zone -> Unix seconds. */
    private function unix(?string $local): ?int
    {
        if (! $local) {
            return null;
        }
        try {
            return Carbon::parse($local, $this->timezone())->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
