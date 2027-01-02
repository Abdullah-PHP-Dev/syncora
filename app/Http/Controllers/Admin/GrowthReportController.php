<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Growth\GrowthAnalyzer;
use App\Services\Growth\GrowthPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Business Growth Intelligence. There is no report id in any address: everything is read by the
 * account the request runs as, so one account can never ask for another's report.
 */
class GrowthReportController extends Controller
{
    public function __construct(private GrowthAnalyzer $analyzer, private GrowthPresenter $presenter) {}

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $state = $this->presenter->state($user);
        // Nothing to show and nothing to start (older accounts, client workspaces).
        if ($state['phase'] === 'new' && ! $state['canStart']) {
            return redirect()->route('admin.connections.index');
        }

        return view('admin.growth.show', ['props' => [
            'initial' => $state,
            'labels' => trans('growth.ui') + ['platforms' => trans('growth.platforms')],
            'locale' => app()->getLocale(),
            'urls' => [
                'start' => route('admin.growth.start'), 'status' => route('admin.growth.status'),
                'connect' => route('admin.connections.index'),
            ],
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => ['nullable', 'string', 'max:2048']]);
        $analysis = $this->analyzer->start($request->user(), $data['url'] ?? null, app()->getLocale());
        if (! $analysis) {
            return response()->json(['message' => __('growth.errors.not_available'), 'state' => $this->presenter->state($request->user())], 409);
        }
        if ($analysis->error === 'invalid_url') {
            return response()->json(['message' => __('growth.errors.invalid_url'), 'state' => $this->presenter->state($request->user())], 422);
        }

        return response()->json(['state' => $this->presenter->state($request->user())]);
    }

    public function status(Request $request): JsonResponse
    {
        $latest = $this->analyzer->latest($request->user());
        if ($latest?->started_at) {
            $this->analyzer->keepMoving($latest);
        }

        return response()->json(['state' => $this->presenter->state($request->user())]);
    }
}
