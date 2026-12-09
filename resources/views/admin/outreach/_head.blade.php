@include('admin.platform-engagement._head')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/outreach.css') }}?v={{ filemtime(public_path('assets/css/outreach.css')) }}">
@endpush
