<svg viewBox="0 0 72 49" aria-hidden="true">
    @if ($scene === 'coast')
        <path fill="#a5e4fa" d="M0 0h72v49H0z"/><circle cx="53" cy="12" r="6" fill="#fff0b4"/>
        <path d="M0 23 13 11l13 13 7-6 15 11H0z" fill="#579094"/><path d="M0 25h72v24H0z" fill="#299cca"/>
        <path d="M0 40c10-7 20-4 29-1 12 3 25-3 43-8v18H0z" fill="#f1d4a1"/>
        <path d="M40 37h19l-3 3H43z" fill="#f59143"/><path d="M49 23v13h9z" fill="#fff8e2"/>
        <path d="M3 33h15m8 4h7m29-6h7" stroke="#d1f5ff" stroke-width="1.2"/>
    @else
        <path fill="{{ $scene === 'plants' ? '#f8e9d6' : '#a1dced' }}" d="M0 0h72v49H0z"/>
        @if ($scene === 'terrace')
            <path d="M0 19 15 10l14 11 36-7 7 3v17H0z" fill="#a5b787"/><path d="M39 32V20h17v12m-20-12 12-10 11 10" fill="#fae6bb"/>
            <path d="M0 30h72v19H0z" fill="#e2b481"/>
        @else
            <path d="M0 32h72v17H0z" fill="#dec1a0"/><circle cx="60" cy="10" r="5" fill="#f8c15f"/>
        @endif
        <path d="M20 37C17 20 11 18 5 17c2 7 6 11 14 14-6-2-11-3-16 0 6 4 11 6 18 5m0 1c-2-14 1-25 9-29 1 10-4 16-8 25 6-11 13-12 19-11-5 6-12 12-19 15m33 1c-7-15-3-20 1-24 4 6 3 13 1 23 4-7 8-10 13-10-3 6-6 10-13 13" fill="#46813b"/>
        <path d="M14 36h15l-3 12h-9Zm36 2h13l-2 10h-9Z" fill="#ba6746"/>
        <path d="M15 36h13m23 2h11" stroke="#f4c98d" stroke-width="2"/>
    @endif
</svg>
