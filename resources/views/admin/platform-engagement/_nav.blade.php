<header class="account-heading pe-head">
    <div>
        <span class="account-eyebrow">{{ __('engagement.title') }}</span>
        <h1>{{ $title }}</h1>
        @isset($intro)<p>{{ $intro }}</p>@endisset
    </div>
    <nav class="pe-tabs" aria-label="{{ __('engagement.title') }}">
        @foreach([
            'overview' => ['admin.platform-engagement.overview', 'admin.platform-engagement.overview'],
            'campaigns' => ['admin.platform-engagement.campaigns.index', 'admin.platform-engagement.campaigns.*'],
            'templates' => ['admin.platform-engagement.templates.index', 'admin.platform-engagement.templates.*'],
            'audience' => ['admin.platform-engagement.audience', 'admin.platform-engagement.audience'],
            'segments' => ['admin.platform-engagement.segments.index', 'admin.platform-engagement.segments.*'],
            'executions' => ['admin.platform-engagement.executions.index', 'admin.platform-engagement.executions.*'],
            'settings' => ['admin.platform-engagement.settings', 'admin.platform-engagement.settings'],
        ] as $tab => [$route, $match])
            <a href="{{ route($route) }}" @class(['active' => request()->routeIs($match)])>{{ __('engagement.nav.'.$tab) }}</a>
        @endforeach
    </nav>
</header>
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
