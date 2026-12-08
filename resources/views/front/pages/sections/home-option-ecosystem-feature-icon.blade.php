@if ($feature === 'google')
    <img src="{{ asset('assets/icons/home-option-integrations/google.svg') }}" alt="" width="28" height="28">
@elseif (in_array($feature, ['ads', 'crm', 'email', 'agent', 'integrations'], true))
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        @switch($feature)
            @case('ads')
                <path d="M3 10v4h4l3 5h2l-2-5m2-8L7 10v4l5 4V6Zm3 3a4 4 0 0 1 0 6m2-8a7 7 0 0 1 0 10"/>
                @break
            @case('crm')
                <path d="M4 14v-3a8 8 0 0 1 16 0v3m-1 2v2a2 2 0 0 1-2 2h-3M4 12h2a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H4v-5Zm16 0h-2a1 1 0 0 0-1 1v3a1 1 0 0 0 1 1h2v-5Z"/>
                <circle cx="12" cy="10" r="1.6"/>
                <path d="M9.5 15a2.5 2.5 0 0 1 5 0"/>
                @break
            @case('email')
                <rect x="2.5" y="5" width="19" height="14" rx="2"/>
                <path d="m3 7 9 6 9-6"/>
                @break
            @case('agent')
                <rect x="4" y="8" width="16" height="12" rx="3"/>
                <path d="M12 8V5M2 13v3m20-3v3m-8 1h-4"/>
                <circle cx="12" cy="3.5" r="1.2"/>
                <path d="M8.5 13h.01m7 0h.01" stroke-width="2.4"/>
                @break
            @case('integrations')
                <path fill="currentColor" d="M9 3a2.5 2.5 0 0 1 5 0h4v5a2.5 2.5 0 0 1 0 5v5h-5a2.5 2.5 0 0 0-5 0H3v-5a2.5 2.5 0 0 0 0-5V3h6Z"/>
                @break
        @endswitch
    </svg>
@else
    @include('front.partials.home-icon', ['icon' => $icon])
@endif
