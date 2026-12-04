{{-- App-wide alert / confirm modal. Loaded in <head> (not deferred) so inline page scripts can call AppDialog. --}}
<link rel="stylesheet" href="{{ asset('assets/css/app-dialog.css') }}?v={{ filemtime(public_path('assets/css/app-dialog.css')) }}" />
<script src="{{ asset('assets/js/app-dialog.js') }}?v={{ filemtime(public_path('assets/js/app-dialog.js')) }}"></script>
