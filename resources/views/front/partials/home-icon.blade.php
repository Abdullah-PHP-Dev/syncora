<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($icon)
        @case('sprout')
            <path d="M12 21v-9M12 16C5 16 3 12 3 6c6 0 9 3 9 8m0-3c0-5 3-8 9-8 0 6-3 10-9 10"/>
            @break
        @case('building')
            <rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 7h1m4 0h1M9 11h1m4 0h1M9 15h1m4 0h1M10 21v-3h4v3"/>
            @break
        @case('spark')
            <path d="m12 2 2.8 6.8L22 12l-7.2 3.2L12 22l-2.8-6.8L2 12l7.2-3.2Z"/><path d="m20 2 .5 1.5L22 4l-1.5.5L20 6l-.5-1.5L18 4l1.5-.5Z"/>
            @break
        @case('calendar')
            <rect x="3" y="5" width="18" height="17" rx="3"/><path d="M7 2v6m10-6v6M3 10h18m-13 5h3v3H8z"/>
            @break
        @case('chart')
            <rect x="3" y="13" width="4" height="8" rx="1"/><rect x="10" y="8" width="4" height="13" rx="1"/><rect x="17" y="3" width="4" height="18" rx="1"/>
            @break
        @case('team')
            <circle cx="9" cy="7" r="4" fill="currentColor" stroke="none"/><path d="M2 20v-3a7 7 0 0 1 14 0v3Z" fill="currentColor" stroke="none"/><path d="M16 3a4 4 0 0 1 0 8m3 3a6 6 0 0 1 3 6"/>
            @break
        @case('link')
            <path d="m10 13 4-4m-6 6-2 2a4 4 0 0 1-5.7-5.7l4-4A4 4 0 0 1 10 6m4 12a4 4 0 0 0 5.7-.3l4-4A4 4 0 0 0 18 8l-2 2" transform="translate(1 -1) scale(.9)"/>
            @break
        @case('shield')
            <path d="M12 2 3 6v6c0 5 5 8 9 10 4-2 9-5 9-10V6L12 2Z"/><path d="m8 12 3 3 5-6"/>
            @break
        @case('check')
            <circle cx="12" cy="12" r="9"/><path d="m7 12 3 3 7-7"/>
            @break
        @case('publish')
            <path d="m21 3-7 18-4-7-7-4L21 3Z"/><path d="m10 14 6-6"/>
            @break
        @case('document')
            <path d="M14 2H5a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9l-7-7Z"/><path d="M14 2v7h7M7 13h10M7 17h7"/>
            @break
        @case('browser')
            <rect x="2" y="3" width="20" height="18" rx="3"/><path d="M2 9h20M6 6h.01M10 6h.01M14 6h.01M7 13h10M7 17h6"/>
            @break
        @case('megaphone')
            <path d="M3 11v3a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1Z"/><path d="M15 9a4 4 0 0 1 0 6m3-9a8 8 0 0 1 0 12"/>
            @break
        @case('contacts')
            <rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="12" cy="10" r="3"/><path d="M7 18a5 5 0 0 1 10 0"/>
            @break
        @case('mail')
            <rect x="2" y="4" width="20" height="16" rx="3"/><path d="m3 6 9 7 9-7"/>
            @break
        @case('bot')
            <rect x="4" y="8" width="16" height="12" rx="4"/><path d="M12 4v4M9 13h.01M15 13h.01M9 17h6M2 13v2m20-2v2"/><circle cx="12" cy="3" r="1"/>
            @break
        @case('globe')
            <circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20Z"/>
            @break
        @case('layers')
            <path d="m12 2 10 5-10 5L2 7l10-5Z"/><path d="m2 12 10 5 10-5M2 17l10 5 10-5"/>
            @break
        @case('chevron-down')
            <path d="m6 9 6 6 6-6"/>
            @break
        @case('play')
            <circle cx="12" cy="12" r="10"/><path d="m10 7 7 5-7 5Z" fill="currentColor" stroke="none"/>
            @break
    @endswitch
</svg>
