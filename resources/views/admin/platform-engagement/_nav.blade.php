{{-- Page header: title, optional intro, optional primary action ($action = [url, label]), then the section tabs. --}}
<header class="pen-header">
    <div class="pen-header-top">
        <div class="pen-header-text">
            <span class="account-eyebrow">{{ __('engagement.title') }}</span>
            <h1>{{ $title }}</h1>
            @if(!empty($intro))<p>{{ $intro }}</p>@endif
        </div>
        @isset($action)
            <a class="btn btn-primary pen-header-action" href="{{ $action[0] }}"><i class="bx bx-plus" aria-hidden="true"></i> {{ $action[1] }}</a>
        @endisset
    </div>
    <nav class="pen-tabs" aria-label="{{ __('engagement.title') }}">
        @foreach([
            'overview' => ['admin.platform-engagement.overview', 'admin.platform-engagement.overview', 'bx-grid-alt'],
            'campaigns' => ['admin.platform-engagement.campaigns.index', 'admin.platform-engagement.campaigns.*', 'bx-paper-plane'],
            'templates' => ['admin.platform-engagement.templates.index', 'admin.platform-engagement.templates.*', 'bx-envelope'],
            'audience' => ['admin.platform-engagement.audience', 'admin.platform-engagement.audience', 'bx-group'],
            'segments' => ['admin.platform-engagement.segments.index', 'admin.platform-engagement.segments.*', 'bx-filter-alt'],
            'executions' => ['admin.platform-engagement.executions.index', 'admin.platform-engagement.executions.*', 'bx-history'],
            'settings' => ['admin.platform-engagement.settings', 'admin.platform-engagement.settings', 'bx-cog'],
        ] as $tab => [$route, $match, $icon])
            <a href="{{ route($route) }}" @class(['active' => request()->routeIs($match)]) @if(request()->routeIs($match)) aria-current="page" @endif><i class="bx {{ $icon }}" aria-hidden="true"></i>{{ __('engagement.nav.'.$tab) }}</a>
        @endforeach
    </nav>
</header>
@if(session('success'))<div class="alert alert-success pen-alert" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger pen-alert" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
