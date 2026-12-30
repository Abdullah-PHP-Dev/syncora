@php($rtl = app()->getLocale() === 'ar')
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>{{ $title }} · {{ __('Socialeaz') }}</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#F4F5F9;font-family:{{ $rtl ? "Tahoma,'Segoe UI',Arial" : "-apple-system,'Segoe UI',Roboto,Arial" }},sans-serif;color:#161B2B;padding:16px;box-sizing:border-box}
.card{max-width:520px;width:100%;background:#fff;border:1px solid #E7E9F0;border-radius:16px;padding:32px;box-sizing:border-box}
h1{font-size:20px;margin:0 0 10px}p{font-size:14px;line-height:1.7;color:#4B5165;margin:0 0 18px}
button{background:#5B3DF5;color:#fff;border:0;border-radius:9px;padding:11px 22px;font-size:14px;font-weight:700;cursor:pointer}
.opt{display:flex;gap:12px;align-items:flex-start;padding:12px 0;border-top:1px solid #EEF0F5;font-size:14px}
.opt small{display:block;color:#6B7385;font-size:12.5px;margin-top:2px}
.ok{background:#DCFCE7;color:#166534;border-radius:10px;padding:10px 14px;font-size:13px;margin-bottom:14px}
.muted{font-size:12.5px;color:#6B7385}.lang{float:{{ $rtl ? 'left' : 'right' }};font-size:12.5px}
a{color:#5B3DF5}
</style>
</head>
<body><main class="card">@yield('body')</main></body>
</html>
