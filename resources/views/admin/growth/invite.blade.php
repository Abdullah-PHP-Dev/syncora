{{-- On the Connection Hub: the way (back) to the growth report. A problem here never costs the page. --}}
@php
    $growth = rescue(function () {
        $analyzer = app(\App\Services\Growth\GrowthAnalyzer::class);
        $latest = $analyzer->latest(auth()->user());
        return match (true) {
            (bool) $latest?->hasReport() => 'report',
            $latest?->status === 'processing' => 'running',
            (bool) $analyzer->waiting(auth()->user()) => 'ready',
            default => null,
        };
    }, null, false);
@endphp
@if ($growth)
    <a href="{{ route('admin.growth.show') }}" class="d-flex align-items-center gap-3 mb-4 p-3 text-decoration-none" style="background:#fff;border:1px solid var(--theme-border,#edf0fa);border-radius:16px;color:var(--theme-ink,#09072d)">
        <span aria-hidden="true" style="display:grid;place-items:center;flex-shrink:0;width:42px;height:42px;border-radius:12px;background:var(--theme-gradient);color:#fff;font-size:22px"><i class="bx bx-trending-up"></i></span>
        <span class="flex-grow-1"><strong class="d-block">{{ __('growth.invite.'.$growth.'.title') }}</strong><small style="color:var(--theme-muted,#626498)">{{ __('growth.invite.'.$growth.'.text') }}</small></span>
        <i class="bx {{ app()->getLocale() === 'ar' ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt' }}" aria-hidden="true" style="font-size:24px"></i>
    </a>
@endif
