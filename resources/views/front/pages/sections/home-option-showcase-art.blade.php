@switch($feature)
    @case('ads')
        <figure class="home-option-showcase-art showcase-ads">
            <ul class="showcase-ad-brands">
                @foreach ([
                    ['home-option-showcases/meta.svg', 'Meta'],
                    ['home-option-integrations/google-ads.svg', 'Google Ads'],
                    ['home-option-integrations/tiktok.svg', 'TikTok'],
                    ['home-option-integrations/snapchat.svg', 'Snapchat'],
                    ['social/x.svg', 'X'],
                    ['home-option-integrations/linkedin.svg', 'LinkedIn'],
                ] as [$mark, $brand])
                    <li><img src="{{ asset('assets/icons/'.$mark) }}" alt="{{ $brand }}" width="24" height="24" loading="lazy"></li>
                @endforeach
            </ul>
            <svg class="showcase-ad-orbit" viewBox="0 0 270 195" fill="none" aria-hidden="true">
                <path d="M23 163C10 96 51 34 113 24c62-11 119 22 135 74" stroke="currentColor" stroke-width="1.4" stroke-dasharray="4 4"/>
            </svg>
            <div class="showcase-ad-screen">
                <div class="showcase-ad-metrics">
                    @foreach (['spend' => 'chart', 'conversions' => 'team', 'cost' => 'link', 'roas' => 'chart'] as $metric => $icon)
                        <div>@include('front.partials.home-icon', ['icon' => $icon]) <span>{{ $showcaseCopy($metric) }}</span></div>
                    @endforeach
                </div>
            </div>
            <svg class="showcase-ad-base" viewBox="0 0 240 27" aria-hidden="true">
                <path d="M34 2h166l37 13-3 6c-1 2-5 4-13 4H32c-6 0-15-5-19-7L3 12Z" fill="#7b8dad"/>
                <path d="M34 2h166l37 13-190 7L3 12Z" fill="#cbd7ec"/>
                <path d="M44 5h148l19 6-170 4-18-3z" fill="#7789a9"/>
                <path d="M48 6h142m-147 2 154-1m-159 3 166-1" fill="none" stroke="#e8eef9" stroke-width=".7" stroke-dasharray="7 2"/>
                <path d="m104 15 40-1 11 3-43 2z" fill="#e6edf9"/>
            </svg>
            <div class="showcase-ad-target" role="img" aria-label="{{ $showcaseCopy('targeting') }}">
                <svg viewBox="0 0 96 83" aria-hidden="true">
                    <circle cx="39" cy="44" r="35" fill="currentColor" opacity=".4"/>
                    <circle cx="44" cy="40" r="35" fill="currentColor"/>
                    <circle cx="44" cy="40" r="27" fill="#fff"/>
                    <circle cx="44" cy="40" r="20" fill="currentColor"/>
                    <circle cx="44" cy="40" r="12" fill="#fff"/>
                    <circle cx="44" cy="40" r="6" fill="currentColor"/>
                    <path d="M44 40 85 11" stroke="var(--theme-ink)" stroke-width="4" stroke-linecap="round"/>
                    <path d="m72 19 2-10 13-8-2 9 9 3-13 9z" fill="currentColor"/>
                </svg>
            </div>
            <img class="showcase-plant" src="{{ asset('assets/icons/home-option-showcases/plant.svg') }}" alt="" width="56" height="88" loading="lazy">
        </figure>
        @break

    @case('crm')
        <figure class="home-option-showcase-art showcase-crm">
            <ol class="showcase-crm-board">
                @foreach (['new' => ['hot', 'warm'], 'qualified' => ['warm'], 'proposal' => ['hot', 'cold'], 'won' => ['hot']] as $stage => $temperatures)
                    <li class="showcase-crm-stage showcase-crm-{{ $stage }}">
                        <strong>{{ $showcaseCopy($stage) }}</strong>
                        @foreach ($temperatures as $temperature)
                            <div class="showcase-crm-lead">
                                <span class="showcase-crm-avatar">@include('front.partials.home-icon', ['icon' => 'team'])</span>
                                <span class="showcase-crm-lines" aria-hidden="true"></span>
                                <span class="showcase-crm-score showcase-crm-score-{{ $temperature }}">{{ $showcaseCopy($temperature) }}</span>
                            </div>
                        @endforeach
                    </li>
                @endforeach
            </ol>
            <svg class="showcase-crm-arrow" viewBox="0 0 240 77" fill="currentColor" aria-hidden="true">
                <path d="M3 69c69 5 148-14 190-49l-15-7c-3-2-2-6 2-7l50-5c4 0 6 3 4 7l-21 40c-2 4-6 4-7 0l-4-13C150 74 67 82 3 72c-4-1-4-3 0-3Z"/>
            </svg>
        </figure>
        @break

    @case('agent')
        <figure class="home-option-showcase-art showcase-agent">
            <div class="showcase-agent-question">
                <span>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="7" r="3.5"/><ellipse cx="12" cy="17" rx="6.5" ry="3.7"/></svg>
                </span>
                <p>{{ $showcaseCopy('question') }}</p>
            </div>
            <svg class="showcase-agent-rays" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" aria-hidden="true"><path d="m5 16 1-10m7 15 7-8m-1 15 9-2"/></svg>
            <div class="showcase-agent-match">
                <span class="home-option-showcase-icon" aria-hidden="true">
                    @include('front.pages.sections.home-option-ecosystem-feature-icon')
                </span>
                <div>
                    <div class="showcase-agent-match-label">
                        <small>{{ $showcaseCopy('matched') }}</small>
                        <span class="showcase-agent-confidence">
                            @include('front.partials.home-icon', ['icon' => 'check'])
                            {{ $showcaseCopy('confidence') }}
                        </span>
                    </div>
                    <strong>{{ $showcaseCopy('hours') }}</strong>
                    <p>{{ $showcaseCopy('approved') }}</p>
                </div>
            </div>
            <p class="showcase-agent-threshold">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v2"/></svg>
                <span>{{ $showcaseCopy('threshold') }}</span>
            </p>
        </figure>
        @break

    @case('email')
        <figure class="home-option-showcase-art showcase-email">
            <img class="showcase-plant" src="{{ asset('assets/icons/home-option-showcases/plant.svg') }}" alt="" width="56" height="88" loading="lazy">
            <div class="showcase-email-envelope">
                <svg viewBox="0 0 190 202" fill="none" aria-hidden="true">
                    <ellipse cx="94" cy="188" rx="91" ry="10" fill="var(--theme-blue)" opacity=".1"/>
                    <path d="M12 102 87 50a13 13 0 0 1 16 0l75 52v75a12 12 0 0 1-12 12H24a12 12 0 0 1-12-12z" fill="var(--theme-blue)" opacity=".72"/>
                    <rect x="27" y="12" width="136" height="142" rx="13" fill="white" stroke="var(--theme-border)" stroke-width="3"/>
                    <rect x="41" y="26" width="108" height="64" rx="8" fill="var(--showcase-blue-soft)"/>
                    <path d="M78 49h50l7 35H72z" fill="var(--theme-blue)"/>
                    <path d="M93 52v-9c0-13 17-13 17 0v9" stroke="var(--theme-ink)" stroke-width="2"/>
                    <path d="M60 61h26l4 23H57z" fill="var(--theme-blue)" opacity=".65"/>
                    <path d="M66 63v-6c0-7 11-7 11 0v6" stroke="var(--theme-ink)" stroke-width="2"/>
                    <path d="m122 50 6-1 7 35h-12z" fill="#174ca8"/>
                    <path d="M82 52h6l-4 32h-9z" fill="#729df7"/>
                    <path d="m12 105 83 57 83-57v72a12 12 0 0 1-12 12H24a12 12 0 0 1-12-12z" fill="var(--showcase-envelope)"/>
                    <path d="m12 105 83 57-83 15z" fill="#6d9bf4"/>
                    <path d="m178 105-83 57 83 15z" fill="#376cda"/>
                    <path d="m12 180 75-61a13 13 0 0 1 16 0l75 61a12 12 0 0 1-12 9H24a12 12 0 0 1-12-9z" fill="var(--showcase-envelope-front)"/>
                    <path d="M16 178l73-57a10 10 0 0 1 13 0l72 57" stroke="#83acff" stroke-width="1.5" opacity=".7"/>
                    <path d="M16 180c3 6 6 7 15 7h128c8 0 12-2 15-6" stroke="#265acd" stroke-width="2" opacity=".65"/>
                    <path d="m164 22 9-10m0 22 13-4M154 16l2-13" stroke="var(--theme-blue)" stroke-width="4" stroke-linecap="round"/>
                </svg>
                <span>{{ $showcaseCopy('offer') }}</span>
                <svg class="showcase-email-pointer" viewBox="0 0 24 28" aria-hidden="true">
                    <path d="M3 2v19l5-5 5 10 4-2-5-10h8z" fill="white" stroke="var(--theme-ink)" stroke-width="1.8" stroke-linejoin="round"/>
                </svg>
            </div>
            <ul class="showcase-email-status">
                @foreach (['delivered', 'opened', 'clicked'] as $status)
                    <li class="showcase-email-{{ $status }}">
                        <span>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">
                                @switch($status)
                                    @case('delivered')
                                        <path d="m21 3-7 18-4-7-7-4L21 3Z"/><path d="m10 14 6-6"/>
                                        @break
                                    @case('opened')
                                        <path d="M2 12s4-6 10-6 10 6 10 6-4 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.5"/>
                                        @break
                                    @case('clicked')
                                        <path d="m9 8 11 6-5 1-2 5-4-12Zm4 8 4 5M5 4l2 2m3-4v3M2 9h3"/>
                                        @break
                                @endswitch
                            </svg>
                        </span>
                        {{ $showcaseCopy($status) }}
                    </li>
                @endforeach
            </ul>
        </figure>
        @break
@endswitch
