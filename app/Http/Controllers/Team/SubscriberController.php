<?php
namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\User;
use App\Services\Subscribers\SubscriberDirectory;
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

        return response()->json($this->directory->profile($subscriber))->header('Cache-Control', 'private, no-store');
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

    /** Only seller accounts are subscribers: never team members or workspace sub-accounts. */
    private function ensureSubscriber(User $subscriber): void
    {
        abort_unless($this->directory->sellers()->whereKey($subscriber->id)->exists(), 404);
    }
}
