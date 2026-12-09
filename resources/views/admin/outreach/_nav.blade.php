{{-- Page header: title, optional intro, optional primary action ($action = [url, label, icon?]), then the section tabs. --}}
<header class="pen-header">
    <div class="pen-header-top">
        <div class="pen-header-text">
            <span class="account-eyebrow">{{ __('outreach.title') }}</span>
            <h1>{{ $title }}</h1>
            @if(!empty($intro))<p>{{ $intro }}</p>@endif
        </div>
        @isset($action)
            <a class="btn btn-primary pen-header-action" href="{{ $action[0] }}"><i class="bx {{ $action[2] ?? 'bx-plus' }}" aria-hidden="true"></i> {{ $action[1] }}</a>
        @endisset
    </div>
    <nav class="pen-tabs" aria-label="{{ __('outreach.title') }}">
        @foreach([
            'overview' => ['admin.outreach.overview', 'admin.outreach.overview', 'bx-grid-alt'],
            'contacts' => ['admin.outreach.contacts.index', 'admin.outreach.contacts.*', 'bx-id-card'],
            'imports' => ['admin.outreach.imports.index', 'admin.outreach.imports.*', 'bx-import'],
            'lists' => ['admin.outreach.lists.index', 'admin.outreach.lists.*', 'bx-list-ul'],
            'campaigns' => ['admin.outreach.campaigns.index', 'admin.outreach.campaigns.*', 'bx-paper-plane'],
        ] as $tab => [$route, $match, $icon])
            <a href="{{ route($route) }}" @class(['active' => request()->routeIs($match)]) @if(request()->routeIs($match)) aria-current="page" @endif><i class="bx {{ $icon }}" aria-hidden="true"></i>{{ __('outreach.nav.'.$tab) }}</a>
        @endforeach
    </nav>
</header>
@if(session('success'))<div class="alert alert-success pen-alert" role="status">{{ session('success') }}</div>@endif
@if(session('error'))<div class="alert alert-danger pen-alert" role="alert">{{ session('error') }}</div>@endif
@if($errors->any())<div class="alert alert-danger pen-alert" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@unless(config('outreach.sending_enabled'))
    @if(request()->routeIs('admin.outreach.overview', 'admin.outreach.campaigns.*'))<div class="pen-note out-off"><i class="bx bx-shield-quarter" aria-hidden="true"></i> {{ __('outreach.overview.sending_off') }}</div>@endif
@endunless
