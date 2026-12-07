<?php

namespace App\Services\PostServices;

use App\Services\PostServices\ApiPostService;
use Carbon\Carbon;
use App\Models\Post;
use App\Models\PostMedia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Support\Ads\PinterestApi;
use App\Support\Ads\PinterestApiException;

/**
 * Pinterest API v5 organic Pins.
 *
 * A Pin always belongs to a board. The composer picks a board per selected
 * account (`pinterest_boards[accountId]`); without one, the account's
 * default board from connect time (`metadata.settings.board_id`) is used.
 * The chosen board is kept in posts.platform_metadata.board_id.
 *
 * Pinterest has no text-only Pin: one image, 2-5 images (a carousel,
 * media_source multiple_image_urls) or one video. The destination link
 * (pinterest_link, else the post URL) and alt text go on the Pin.
 *
 * Tokens go through PinterestApi (continuous refresh, rotation shared with
 * the account's other Pinterest rows).
 */
class PinterestPostService
{
    public const MAX_IMAGES = 5;

    protected $api, $baseUrl, $post, $media;

    /** Why the last client() call had no usable token. */
    private ?string $tokenError = null;

    public function __construct(ApiPostService $api, Post $post, PostMedia $media)
    {
        $this->api = $api;
        $this->media = $media;
        $this->post = $post;
        $this->baseUrl = adminSetting('posts.pinterest.base_url') ?: 'https://api.pinterest.com/v5/';
    }

    /** A PinterestApi client for the post's account, its token fresh; null when it can't be. */
    protected function client(Post $post): ?PinterestApi
    {
        $this->tokenError = null;
        $account = $post->socialAccount;
        if (! $account || (! $account->access_token && ! $account->refresh_token)) {
            $this->tokenError = __('pinterest_builder.post.reconnect');

            return null;
        }

        try {
            $client = PinterestApi::forAccount($account);
            $client->accessToken();

            return $client;
        } catch (PinterestApiException $e) {
            Log::info('Pinterest token refresh failed.', ['post_id' => $post->id, 'status' => $e->status]);
            $this->tokenError = $e->getMessage();

            return null;
        }
    }

    /** Kept for callers that only need a yes/no on the token. */
    protected function ensureValidToken($post)
    {
        return $this->client($post) !== null;
    }

    /**
     * Which media a Pin can carry: one video, one image, or 2-5 images.
     * Returns an error message, or null when the set is fine.
     */
    public static function mediaProblem(array $media): ?string
    {
        if ($media === []) {
            return __('pinterest_builder.post.needs_media');
        }
        $videos = count(array_filter($media, fn ($m) => ($m['media_type'] ?? null) === 'video'));
        if ($videos > 0 && count($media) > 1) {
            return __('pinterest_builder.post.one_video');
        }
        if ($videos === 0 && count($media) > self::MAX_IMAGES) {
            return __('pinterest_builder.post.max_images', ['max' => self::MAX_IMAGES]);
        }

        return null;
    }

    public function store($data, $pages)
    {
        $results = [];
        $errors = [];
        $successCount = 0;

        if (isset($data['uploaded_media'])) {
            // Uploaded once by PostController and shared by every platform.
            $uploadResult = ['success' => true, 'media' => $data['uploaded_media']];
        } elseif (! empty($data['ai_image_url'])) {
            $uploadResult = ['success' => true, 'media' => [[
                'media_type' => 'image', 'url' => $data['ai_image_url'], 'file_name' => basename((string) parse_url($data['ai_image_url'], PHP_URL_PATH)),
                'file_size' => null, 'width' => null, 'height' => null, 'alt_text' => null,
            ]]];
        } else {
            $uploadResult = $this->uploadMediaToS3($data['media'] ?? []);
        }

        if (! $uploadResult['success']) {
            return ['success' => false, 'message' => $uploadResult['message']];
        }
        if ($problem = self::mediaProblem($uploadResult['media'])) {
            return ['success' => false, 'message' => $problem];
        }

        $boards = is_array($data['pinterest_boards'] ?? null) ? $data['pinterest_boards'] : [];
        $link = ($data['pinterest_link'] ?? null) ?: ($data['url'] ?? null);
        $altText = isset($data['pinterest_alt_text']) ? trim((string) $data['pinterest_alt_text']) : '';

        foreach ($pages as $page) {
            $boardId = (string) (($boards[$page->id] ?? null) ?: ($page->metadata['settings']['board_id'] ?? ''));
            if ($boardId === '') {
                $errors[] = [
                    'page_id' => $page->platform_account_id,
                    'page_name' => $page->name,
                    'message' => __('pinterest_builder.post.no_board', ['account' => $page->name]),
                ];

                continue;
            }

            try {
                $post = $this->post::create([
                    'title'            => $data['title'] ?? Auth::user()->name,
                    'post_id'          => null,
                    'platform'         => 'pinterest',
                    'visibility'       => 'public',
                    'user_id'          => Auth::id(),
                    'social_account_id'  => $page->id,
                    'post_category_id' => $data['category_id'] ?? 1,
                    'group_id'         => $data['group_id'] ?? null,
                    'page_id'          => $page->platform_account_id,
                    'content'          => $data['content'] ?? null,
                    'schedule_mode'    => $data['schedule_mode'] ?? 0,
                    'schedule_at'      => $data['schedule_at'] ?? null,
                    'expiry_mode'      => $data['expiry_mode'] ?? 0,
                    'expiry_at'        => $data['expiry_at'] ?? null,
                    'status'           => 'pending',
                    'platform_metadata' => array_filter([
                        'board_id' => $boardId,
                        'link'     => $link,
                        'alt_text' => $altText !== '' ? $altText : null,
                    ]),
                ]);

                foreach (array_values($uploadResult['media']) as $index => $media) {
                    $this->media::create([
                        'platform'         => 'pinterest',
                        'post_id'          => $post->id,
                        'visibility'       => 'public',
                        'user_id'          => Auth::id(),
                        'social_account_id'  => $page->id,
                        'post_category_id' => $data['category_id'] ?? 1,
                        'media_url'        => $media['url'],
                        'media_type'       => $media['media_type'],
                        'file_name'        => $media['file_name'] ?? null,
                        'file_size'        => $media['file_size'] ?? null,
                        'width'            => $media['width'] ?? null,
                        'height'           => $media['height'] ?? null,
                        'duration_seconds' => $media['duration_seconds'] ?? null,
                        'thumbnail_url'    => $media['thumbnail_url'] ?? null,
                        'alt_text'         => $media['alt_text'] ?? null,
                        'media_asset_id'   => $media['media_asset_id'] ?? null,
                        'sort_order'       => $index,
                    ]);
                }

                $successCount++;
                $results[] = $post;
            } catch (\Exception $e) {
                $errors[] = [
                    'page_id'   => $page->platform_account_id,
                    'page_name' => $page->name,
                    'message'   => $e->getMessage(),
                ];
            }
        }

        return [
            'success'       => $successCount > 0,
            'total_pages'   => count($pages),
            'success_count' => $successCount,
            'error_count'   => count($errors),
            'data'          => $results,
            'errors'        => $errors,
            'message'       => $successCount > 0
                ? trans_choice('pinterest_builder.post.created', $successCount, ['count' => $successCount])
                : ($errors[0]['message'] ?? __('pinterest_builder.post.failed')),
        ];
    }

    public function publishPost($post)
    {
        $owner = \App\Models\User::findOrFail($post->user_id);
        app(\App\Services\PackageAccessService::class)->authorize($owner, 'publishing');
        // Recheck pending legacy records too; the ledger prevents retry double charging.
        app(\App\Services\PackageUsageService::class)->reserve($owner, 'scheduled_published_posts', 1, 'post:'.$post->id);

        $client = $this->client($post);
        if (! $client) {
            return $this->fail($post, $this->tokenError ?: __('pinterest_builder.post.reconnect'));
        }

        $meta = $post->platform_metadata ?? [];
        $boardId = ($meta['board_id'] ?? null) ?: ($post->socialAccount->metadata['settings']['board_id'] ?? null);

        if (! $boardId) {
            return $this->fail($post, __('pinterest_builder.post.no_board', ['account' => $post->socialAccount->name]));
        }

        $items = $post->media()->orderBy('sort_order')->orderBy('id')->get();
        $problem = self::mediaProblem($items->map(fn ($m) => ['media_type' => $m->media_type])->all());
        if ($problem) {
            return $this->fail($post, $problem);
        }

        $first = $items->first();
        if ($first->media_type === 'video') {
            $mediaSource = $this->registerAndUploadVideo($first, $post, $client);

            if (! ($mediaSource['success'] ?? false)) {
                return $this->fail($post, $mediaSource['message'] ?? __('pinterest_builder.post.video_failed'));
            }

            $mediaSource = $mediaSource['media_source'];
        } elseif ($items->count() > 1) {
            $mediaSource = [
                'source_type' => 'multiple_image_urls',
                'items'       => $items->map(fn ($m) => array_filter([
                    'url'   => $m->media_url,
                    'link'  => $meta['link'] ?? null,
                ]))->values()->all(),
            ];
        } else {
            $mediaSource = ['source_type' => 'image_url', 'url' => $first->media_url];
        }

        $payload = array_filter([
            'board_id'     => (string) $boardId,
            'title'        => Str::limit((string) ($post->title ?? ''), 100, ''),
            'description'  => Str::limit((string) ($post->content ?? ''), 800, ''),
            'link'         => $meta['link'] ?? null,
            'alt_text'     => isset($meta['alt_text']) ? Str::limit((string) $meta['alt_text'], 500, '') : null,
            'media_source' => $mediaSource,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $pin = $client->post('pins', $payload);
        } catch (PinterestApiException $e) {
            return $this->fail($post, $e->getMessage(), $e->status);
        }

        if (empty($pin['id'])) {
            return $this->fail($post, __('pinterest_builder.post.no_id'));
        }

        $post->update([
            'post_id'       => (string) $pin['id'],
            'post_url'      => 'https://www.pinterest.com/pin/' . $pin['id'] . '/',
            'status'        => 'completed',
            'error_message' => null,
        ]);

        return ['success' => true, 'id' => $post->post_id];
    }

    /**
     * Impressions, saves, clicks, comments and reactions of a published
     * Pin (GET pins/{id}/analytics; Pinterest keeps 90 days). Video Pins
     * also report views (VIDEO_MRC_VIEW). Counts Pinterest does not return
     * are left as they are. Never changes the post's status.
     */
    public function syncEngagement(Post $post): bool
    {
        if (! $post->post_id) {
            return false;
        }
        $client = $this->client($post);
        if (! $client) {
            $this->recordSync($post, [], ['token' => $this->tokenError ?: __('pinterest_builder.post.reconnect')]);

            return false;
        }

        $video = $post->media()->where('media_type', 'video')->exists();
        $metrics = ['IMPRESSION', 'SAVE', 'PIN_CLICK', 'OUTBOUND_CLICK', 'TOTAL_COMMENTS', 'TOTAL_REACTIONS'];
        if ($video) {
            $metrics[] = 'VIDEO_MRC_VIEW';
        }
        $since = $post->published_at ?? $post->created_at ?? now();
        $start = Carbon::parse($since)->max(now()->subDays(89))->min(now());

        try {
            $body = $client->get('pins/' . rawurlencode((string) $post->post_id) . '/analytics', [
                'start_date'   => $start->toDateString(),
                'end_date'     => now()->toDateString(),
                'metric_types' => $metrics,
            ]);
        } catch (PinterestApiException $e) {
            $this->recordSync($post, [], ['analytics' => $e->getMessage()]);

            return false;
        }

        $all = is_array($body['all'] ?? null) ? $body['all'] : [];
        $values = array_merge(
            is_array($all['summary_metrics'] ?? null) ? $all['summary_metrics'] : [],
            is_array($all['lifetime_metrics'] ?? null) ? $all['lifetime_metrics'] : [],
        );
        $int = fn (string $key) => array_key_exists($key, $values) && is_numeric($values[$key]) ? (int) $values[$key] : null;

        $fill = array_filter([
            'impressions' => $int('IMPRESSION'),
            'saves'       => $int('SAVE'),
            'clicks'      => $int('OUTBOUND_CLICK'),
            'comments'    => $int('TOTAL_COMMENTS'),
            'likes'       => $int('TOTAL_REACTIONS'),
            'views'       => $video ? $int('VIDEO_MRC_VIEW') : null,
        ], fn ($v) => $v !== null);

        if ($values !== []) {
            $fill['analytics_data'] = array_merge(is_array($post->analytics_data) ? $post->analytics_data : [], [
                'pinterest' => array_intersect_key($values, array_flip($metrics)),
                'pinterest_window' => ['start' => $start->toDateString(), 'end' => now()->toDateString()],
            ]);
        }
        $this->recordSync($post, $fill, []);

        return $fill !== [];
    }

    private function recordSync(Post $post, array $fill, array $errors): void
    {
        $post->forceFill($fill + [
            'platform_metadata' => array_merge($post->platform_metadata ?? [], [
                'engagement_synced_at' => now()->toIso8601String(),
                'engagement_errors' => $errors ?: null,
            ]),
        ])->save();
    }

    private function fail(Post $post, string $message, ?int $status = null): array
    {
        $post->update(['status' => 'failed', 'error_message' => $message]);

        return ['success' => false, 'status' => $status, 'message' => $message];
    }

    /**
     * Pinterest's video Pin flow is a 4-step async process: register the
     * upload (POST /media), upload the actual file to the returned
     * pre-signed S3 URL using the returned upload_parameters as form
     * fields, poll GET /media/{id} until status=succeeded, then reference
     * the media_id in the Pin's media_source.
     */
    private function registerAndUploadVideo($mediaItem, $post, PinterestApi $client): array
    {
        try {
            $registration = $client->post('media', ['media_type' => 'video']);
        } catch (PinterestApiException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        $mediaId = $registration['media_id'] ?? null;
        $uploadUrl = $registration['upload_url'] ?? null;
        $uploadParameters = $registration['upload_parameters'] ?? [];

        if (! $mediaId || ! $uploadUrl) {
            return ['success' => false, 'message' => __('pinterest_builder.post.video_failed')];
        }

        $download = Http::timeout(120)->get($mediaItem->media_url);
        if (! $download->successful()) {
            return ['success' => false, 'message' => __('pinterest_builder.post.video_fetch')];
        }

        // The pre-signed upload target is not Pinterest's API: its form
        // fields go alongside the file, with no Bearer token.
        $uploadResponse = Http::asMultipart()->timeout(300)
            ->attach('file', $download->body(), $mediaItem->file_name ?: 'video.mp4')
            ->post($uploadUrl, $uploadParameters);

        if (! $uploadResponse->successful()) {
            return ['success' => false, 'message' => __('pinterest_builder.post.video_failed')];
        }

        for ($attempt = 0; $attempt < 15; $attempt++) {
            try {
                $status = $client->get('media/' . rawurlencode((string) $mediaId))['status'] ?? null;
            } catch (PinterestApiException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }

            if ($status === 'succeeded') {
                return [
                    'success'      => true,
                    'media_source' => array_filter([
                        'source_type'     => 'video_id',
                        'media_id'        => (string) $mediaId,
                        'cover_image_url' => $mediaItem->thumbnail_url ?: null,
                        // Without a cover image Pinterest needs a key frame.
                        'cover_image_key_frame_time' => $mediaItem->thumbnail_url ? null : 1,
                    ], fn ($v) => $v !== null),
                ];
            }

            if ($status === 'failed') {
                return ['success' => false, 'message' => __('pinterest_builder.post.video_processing')];
            }

            sleep(4);
        }

        return ['success' => false, 'message' => __('pinterest_builder.post.video_timeout')];
    }

    public function destroy($post)
    {
        $client = $this->client($post);
        if (! $client) {
            return ['success' => false, 'message' => $this->tokenError ?: __('pinterest_builder.post.reconnect'), 'status' => 401];
        }

        try {
            $client->delete('pins/' . rawurlencode((string) $post->post_id));
        } catch (PinterestApiException $e) {
            // Already gone on Pinterest: nothing left to delete there.
            if ($e->status === 404) {
                return ['success' => true, 'status' => 404];
            }

            return ['success' => false, 'message' => $e->getMessage(), 'status' => $e->status];
        }

        return ['success' => true, 'status' => 204];
    }

    protected function uploadMediaToS3($files)
    {
        try {
            $media = [];

            foreach ($files as $file) {
                $extension = strtolower($file->getClientOriginalExtension());
                $fileName = time() . '_' . uniqid() . '.' . $extension;
                $s3Path = "uploads/pinterest/media/{$fileName}";

                Storage::disk('r2')->put($s3Path, file_get_contents($file->getRealPath()), ['visibility' => 'public']);

                $videoExtensions = ['mp4', 'mov', 'm4v'];
                $mediaType = in_array($extension, $videoExtensions) ? 'video' : 'image';

                $width = null;
                $height = null;

                if ($mediaType === 'image') {
                    $imageInfo = @getimagesize($file->getRealPath());
                    if ($imageInfo) {
                        $width = $imageInfo[0];
                        $height = $imageInfo[1];
                    }
                }

                $media[] = [
                    'media_type' => $mediaType,
                    'file_name'  => $fileName,
                    'file_size'  => $file->getSize(),
                    'width'      => $width,
                    'height'     => $height,
                    'alt_text'   => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                    'url'        => Storage::disk('r2')->url($s3Path),
                ];
            }

            return ['success' => true, 'media' => $media];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}
