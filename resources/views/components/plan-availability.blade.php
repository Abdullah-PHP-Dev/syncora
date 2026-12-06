{{-- Live plan values for the given package_features keys, read from the same
     catalogue as the pricing page, so product pages never hard-code limits. --}}
@props(['keys' => [], 'headingId' => 'plan-availability-title'])
@php
    $presentation = app(\App\Services\PackagePresentationService::class);
    ['plans' => $plans, 'features' => $features] = $presentation->catalog();
    $rows = collect($keys)->map(fn ($key) => $features->firstWhere('key', $key))->filter()->values();
@endphp
@if($plans->isNotEmpty() && $rows->isNotEmpty())
<section {{ $attributes->class(['feature-plans']) }} aria-labelledby="{{ $headingId }}">
    <div class="feature-section-heading"><p class="theme-eyebrow">{{ __('PLAN AVAILABILITY') }}</p><h2 id="{{ $headingId }}">{{ __('What each plan includes.') }}</h2><p class="feature-workflow-description">{{ __('Values below come straight from our current plans.') }} <a href="{{ route('pricing') }}">{{ __('Compare all plans') }}</a></p></div>
    <div class="feature-plans-scroll" role="region" aria-labelledby="{{ $headingId }}" tabindex="0">
        <table class="feature-plans-table">
            <thead><tr><th scope="col"><span class="sr-only">{{ __('Feature') }}</span></th>@foreach($plans as $plan)<th scope="col">{{ $plan->name }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach($rows as $feature)
                <tr><th scope="row">{{ $feature->name }}</th>
                @foreach($plans as $plan)
                    @php($value = $plan->entitlement_settings[$feature->key] ?? null)
                    <td>@if($feature->type === 'boolean' && $value === true)<span class="feature-plans-yes" aria-label="{{ __('Included') }}">✓</span>@elseif($feature->type === 'boolean' && $value === false)<span class="feature-plans-no" aria-label="{{ __('Not included') }}">—</span>@else{{ $presentation->value($plan, $feature) }}@endif</td>
                @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif
