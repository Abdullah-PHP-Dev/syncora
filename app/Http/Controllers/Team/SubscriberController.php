<?php
namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\User;
use App\Services\Security\AdminActionOtp;
use App\Services\Subscribers\SubscriberDirectory;
use App\Services\Subscribers\SubscriptionAdminEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class SubscriberController extends Controller
{
    public function __construct(private SubscriberDirectory $directory)
    {
    }

    public function index()
    {
        return view('team.subscribers');
    }

    /** List data for the Vue page: summary tiles, plans, one page of subscribers. */
    public function data(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'plan' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(SubscriberDirectory::STATUSES)],
            'sort' => ['nullable', Rule::in(SubscriberDirectory::SORTS)],
            'date_field' => ['nullable', Rule::in(SubscriberDirectory::DATE_FIELDS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->directory->search($filters);
        $today = today();

        return response()->json([
            'summary' => $this->directory->summary(),
            'plans' => Bundle::query()->orderByDesc('is_free')->orderBy('sort_order')->orderBy('id')->get()->map(fn ($plan) => ['id' => $plan->id, 'name' => $plan->name])->all(),
            'items' => collect($page->items())->map(function (User $user) use ($today) {
                $subscription = $user->subscription;

                return [
                    'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'mobile' => $user->mobile,
                    'plan' => $subscription ? ($subscription->bundle?->name ?? $subscription->bundle_name) : null,
                    'cycle' => $subscription ? ($subscription->billing_period == 12 ? 'yearly' : 'monthly') : null,
                    'status' => $this->directory->status($subscription),
                    'end_date' => $subscription?->end_date?->toDateString(),
                    'days_left' => $subscription?->end_date ? (int) $today->diffInDays($subscription->end_date, false) : null,
                    'total_paid' => round((float) $user->total_paid, 2),
                    'accounts' => (int) $user->accounts_count, 'posts' => (int) $user->posts_count,
                    'joined_at' => $user->created_at?->toIso8601String(),
                    'last_paid_at' => $user->last_paid_at ? Carbon::parse($user->last_paid_at)->toIso8601String() : null,
                    'last_seen_at' => $user->last_seen_at ? Carbon::parse($user->last_seen_at)->toIso8601String() : null,
                ];
            })->all(),
            'pagination' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(User $subscriber)
    {
        $this->ensureSubscriber($subscriber);

        return view('team.subscriber-show', ['subscriber' => $subscriber]);
    }

    /** Everything about one subscriber, for the Vue profile page. */
    public function profile(User $subscriber): JsonResponse
    {
        $this->ensureSubscriber($subscriber);

        $editor = app(SubscriptionAdminEditor::class);
        $canEdit = request()->user()->hasRole('admin');

        return response()->json($this->directory->profile($subscriber) + ['editor' => [
            'can_edit' => $canEdit,
            'current' => $editor->current($subscriber),
            'changes' => $editor->count($subscriber),
            'plans' => $canEdit ? Bundle::query()->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'name_en', 'name_ar', 'price', 'is_free', 'is_active'])
                ->map(fn (Bundle $b) => ['id' => $b->id, 'name' => $b->name, 'price' => (float) $b->price, 'free' => (bool) $b->is_free, 'active' => (bool) $b->is_active])->values() : [],
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** Posts and payments over a chosen date range, for the profile chart. */
    public function activity(Request $request, User $subscriber): JsonResponse
    {
        $this->ensureSubscriber($subscriber);
        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($range['from']);
        $to = Carbon::parse($range['to']);
        abort_if($from->diffInDays($to) > 3660, 422, 'Choose a range of ten years or less.');

        return response()->json($this->directory->activity($subscriber, $from, $to))->header('Cache-Control', 'private, no-store');
    }

    /** One page of the subscriber's history, for the Timeline tab. */
    public function history(Request $request, User $subscriber): JsonResponse
    {
        $this->ensureSubscriber($subscriber);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(['payment', 'plan', 'connection', 'support', 'account'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->directory->history($subscriber, $filters['type'] ?? null, (int) ($filters['page'] ?? 1)))->header('Cache-Control', 'private, no-store');
    }

    /** Step 1 of an admin plan change: email the signed-in admin a code for this exact change. */
    public function requestChangeCode(Request $request, User $subscriber, AdminActionOtp $otp): JsonResponse
    {
        $this->ensureSubscriber($subscriber);
        [$bundle, $end] = $this->validatedChange($request);
        $admin = $request->user();
        $locale = app()->getLocale();
        $current = app(SubscriptionAdminEditor::class)->current($subscriber);
        $t = fn ($k) => trans('notifications.admin_otp.'.$k, [], $locale);

        $wait = $otp->send($admin, 'subscription-change', SubscriptionAdminEditor::fingerprint($subscriber, $bundle, $end->toDateString()), [
            [$t('subscriber'), $subscriber->name.' ('.$subscriber->email.')'],
            [$t('plan'), ($current['plan'] ?? '—').' → '.$bundle->name_en],
            [$t('expiry'), ($current['end_date'] ?? '—').' → '.$end->toDateString()],
        ], $locale, $subscriber->id, $request->ip());

        if ($wait !== null) {
            return response()->json(['message' => __('Please wait :seconds seconds before asking for another code.', ['seconds' => $wait]), 'retry_after' => $wait], 429);
        }

        return response()->json(['sent_to' => AdminActionOtp::mask($admin->email), 'minutes' => AdminActionOtp::MINUTES,
            'expires_in' => AdminActionOtp::MINUTES * 60, 'resend_in' => AdminActionOtp::RESEND_SECONDS]);
    }

    /** Step 2: check the code, then change the plan and expiry date and log it. */
    public function updateSubscription(Request $request, User $subscriber, AdminActionOtp $otp, SubscriptionAdminEditor $editor): JsonResponse
    {
        $this->ensureSubscriber($subscriber);
        [$bundle, $end] = $this->validatedChange($request);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'code' => ['required', 'digits:6'],
        ]);

        $result = $otp->verify($request->user(), 'subscription-change', SubscriptionAdminEditor::fingerprint($subscriber, $bundle, $end->toDateString()), $data['code']);
        if ($result !== 'ok') {
            $messages = [
                'missing' => __('The code has expired. Send a new code and try again.'),
                'mismatch' => __('This code was sent for different values. Send a new code for this change.'),
                'locked' => __('Too many wrong codes. Send a new code and try again.'),
                'wrong' => __('That code is not correct.'),
            ];

            return response()->json(['message' => $messages[$result], 'errors' => ['code' => [$messages[$result]]], 'reason' => $result], 422);
        }

        $editor->apply($subscriber, $bundle, $end, $data['reason'], $request->user(), $request->ip());

        return response()->json(['ok' => true, 'current' => $editor->current($subscriber)]);
    }

    /** One page of administrator changes to this subscriber's plan. */
    public function changeLog(Request $request, User $subscriber, SubscriptionAdminEditor $editor): JsonResponse
    {
        $this->ensureSubscriber($subscriber);
        $page = (int) ($request->validate(['page' => ['nullable', 'integer', 'min:1']])['page'] ?? 1);

        return response()->json($editor->log($subscriber, $page))->header('Cache-Control', 'private, no-store');
    }

    /** @return array{0: Bundle, 1: Carbon} */
    private function validatedChange(Request $request): array
    {
        $data = $request->validate([
            'bundle_id' => ['required', 'integer', Rule::exists('bundles', 'id')],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:'.today()->addYears(10)->toDateString()],
        ]);

        return [Bundle::findOrFail($data['bundle_id']), Carbon::createFromFormat('Y-m-d', $data['end_date'])->startOfDay()];
    }

    /** Only seller accounts are subscribers: never team members or workspace sub-accounts. */
    private function ensureSubscriber(User $subscriber): void
    {
        abort_unless($this->directory->sellers()->whereKey($subscriber->id)->exists(), 404);
    }
}
