<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\SubscriptionPerformance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** JSON feeds for the admin subscriptions dashboard (admin/dashboard-subscriptions.blade.php). */
class AdminDashboardController extends Controller
{
    public function __construct(private SubscriptionPerformance $performance)
    {
    }

    public function data(Request $request): JsonResponse
    {
        $now = now();
        $validated = $request->validate(['month' => 'nullable|integer|min:1|max:'.$now->month]);
        $locale = app()->getLocale();

        return $this->json([
            'generated_at' => $now->toIso8601String(),
            'finance' => $this->performance->snapshot($now, (int) ($validated['month'] ?? $now->month)),
            'activity_counts' => $this->performance->activityCounts(),
            'plans' => $this->performance->plans($locale),
            'users_by_plan' => $this->performance->usersByPlan($now, $locale),
            'recent' => $this->performance->recent(),
        ]);
    }

    public function chart(Request $request): JsonResponse
    {
        $now = now();
        $validated = $request->validate([
            'view' => 'required|in:yearly,monthly,weekly,daily',
            'date' => 'nullable|date_format:Y-m-d|after_or_equal:'.$now->copy()->startOfYear()->toDateString().'|before_or_equal:'.$now->toDateString(),
        ]);
        $anchor = isset($validated['date']) ? Carbon::parse($validated['date']) : $now->copy();

        return $this->json($this->performance->chart($now, $validated['view'], $anchor));
    }

    public function subscribers(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => 'nullable|date_format:Y-m-d|before_or_equal:'.now()->toDateString()]);

        return $this->json($this->performance->daily(isset($validated['date']) ? Carbon::parse($validated['date']) : now()));
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
