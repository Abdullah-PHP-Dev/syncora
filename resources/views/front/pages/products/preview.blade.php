@switch($visual)
    @case('business')
        <div class="feature-preview-heading">
            <span class="theme-icon theme-icon-{{ $product['color'] }}">@include('front.partials.home-icon', ['icon' => $product['icon']])</span>
            <div><strong>{{ $copy($product['title']) }}</strong><small>{{ __('home_option_one.business_suite') }}</small></div>
        </div>
        <img src="{{ asset('assets/images/home-theme/option-one-business-hero.webp') }}" width="1200" height="800" alt="{{ __('home_option_one.business_art_alt') }}">
        @break
    @case('content')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-purple">@include('front.partials.home-icon', ['icon' => 'spark'])</span><div><strong>{{ __('Create something worth sharing.') }}</strong><small>{{ __('From first draft to your next post.') }}</small></div></div>
        <img src="{{ asset('assets/images/home-theme/copilot-composer.webp') }}" width="438" height="113" alt="{{ __('AI Copilot composer with Generate, Rewrite, Social ideas and Hashtags tools') }}">
        <img src="{{ asset('assets/images/home-theme/copilot-post.webp') }}" width="509" height="131" alt="{{ __('Generated product post with a caption and social platform icons') }}">
        @break
    @case('ai')
        <div class="feature-ai-orb">@include('front.partials.home-icon', ['icon' => 'spark'])</div>
        <div class="feature-ai-prompt"><strong>{{ __('Your next idea starts here.') }}</strong><p>{{ __('Ideas · Captions · Hashtags') }}</p></div>
        <img src="{{ asset('assets/images/home-theme/copilot-composer.webp') }}" width="438" height="113" alt="{{ __('AI Copilot composer with Generate, Rewrite, Social ideas and Hashtags tools') }}">
        @break
    @case('analytics')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-green">@include('front.partials.home-icon', ['icon' => 'chart'])</span><div><strong>{{ __('Analytics that drive growth.') }}</strong><small>{{ __('Understand the story behind your results.') }}</small></div></div>
        <div class="mock-card">
            <div class="mock-metrics">@foreach(['Reach', 'Engagement', 'Followers', 'Posts'] as $metric)<div><small>{{ __($metric) }}</small><span class="mock-line mock-line-strong"></span></div>@endforeach</div>
            <div class="mock-bars" aria-hidden="true">@foreach([40, 52, 47, 63, 58, 72, 68] as $h)<span style="height: {{ $h }}%"></span>@endforeach</div>
            <p class="feature-preview-note">{{ __('Illustrative preview. Your dashboard shows your own data.') }}</p>
        </div>
        @break
    @case('scheduling')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'calendar'])</span><div><strong>{{ __('Your next month, organized.') }}</strong><small>{{ __('Create today. Publish on your schedule.') }}</small></div></div>
        <img src="{{ asset('assets/images/home-theme/planner.webp') }}" width="496" height="226" alt="{{ __('Content planner with a monthly calendar of Instagram, TikTok and LinkedIn posts') }}">
        @break
    @case('collaboration')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'team'])</span><div><strong>{{ __('A shared space for great work.') }}</strong><small>{{ __('Create · Review · Approve') }}</small></div></div>
        <img src="{{ asset('assets/images/home-theme/approvals.webp') }}" width="516" height="155" alt="{{ __('Team workspace showing content approvals and review requests') }}">
        <div class="feature-team-row">@foreach(['sarah','james','emma'] as $person)<img src="{{ asset('assets/images/home-theme/'.$person.'.png') }}" width="48" height="48" alt="">@endforeach<span>{{ __('Keep everyone in sync') }}</span></div>
        @break
    @case('engagement')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-pink">@include('front.partials.home-icon', ['icon' => 'team'])</span><div><strong>{{ __('Conversations, connected.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="feature-inbox-tabs"><span>{{ __('Messages') }}</span><span>{{ __('Comments') }}</span></div>
        @foreach([['sarah','Instagram','Thanks for sharing!'],['james','Facebook','Could you tell me more?'],['emma','LinkedIn','Love this idea.']] as [$photo,$channel,$message])
        <div class="feature-message"><img src="{{ asset('assets/images/home-theme/'.$photo.'.png') }}" width="44" height="44" alt=""><div><strong>{{ $channel }}</strong><p>{{ __($message) }}</p></div><span class="feature-message-dot" aria-hidden="true"></span></div>
        @endforeach
        @break
    @case('integrations')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-purple">@include('front.partials.home-icon', ['icon' => 'team'])</span><div><strong>{{ __('Your workspace, connected.') }}</strong><small>{{ __('Social channels & services') }}</small></div></div>
        <div class="feature-connection-scene">
            <div class="feature-connection-ring feature-connection-ring-outer" aria-hidden="true"></div>
            <div class="feature-connection-ring feature-connection-ring-inner" aria-hidden="true"></div>
            <svg class="feature-connection-lines" viewBox="0 0 400 360" preserveAspectRatio="none" aria-hidden="true">
                <defs><linearGradient id="connection-gradient"><stop stop-color="#00bfff"/><stop offset="1" stop-color="#004cff"/></linearGradient></defs>
                <path d="M200 180 C140 180 140 72 80 72 M200 180 V36 M200 180 C260 180 260 72 320 72 M200 180 H360 M200 180 C260 180 260 288 320 288 M200 180 V324 M200 180 C140 180 140 288 80 288 M200 180 H40"/>
                <g><circle cx="136" cy="119" r="4"/><circle cx="200" cy="96" r="4"/><circle cx="264" cy="119" r="4"/><circle cx="300" cy="180" r="4"/><circle cx="264" cy="241" r="4"/><circle cx="200" cy="264" r="4"/><circle cx="136" cy="241" r="4"/><circle cx="100" cy="180" r="4"/></g>
            </svg>
            <div class="feature-integration-hub"><img src="{{ asset('assets/images/home-theme/apple-touch-icon.png') }}" width="80" height="80" alt="Socialeaz"><span aria-hidden="true">Socialeaz</span></div>
            @foreach(['Instagram','Facebook','LinkedIn','YouTube','TikTok','Snapchat','WhatsApp','Email Marketing'] as $platform)
                <span class="feature-platform-icon feature-platform-{{ str_replace(' ', '-', strtolower($platform)) }} feature-orbit-node feature-orbit-node-{{ $loop->iteration }}" role="img" aria-label="{{ __($platform) }}" title="{{ __($platform) }}">@include('front.partials.social-brand-icon', ['platform' => $platform])</span>
            @endforeach
            <span class="feature-connection-spark feature-connection-spark-one" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'spark'])</span>
            <span class="feature-connection-spark feature-connection-spark-two" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'spark'])</span>
        </div>
        <p class="feature-preview-note">{{ __('Explore available connections in your workspace.') }}</p>
        @break
    @case('ads')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-pink">@include('front.partials.home-icon', ['icon' => 'megaphone'])</span><div><strong>{{ __('Every ad platform, one view.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="mock-card">
            <div class="mock-metrics">@foreach(['Spend', 'Conversions', 'Cost per result', 'ROAS'] as $metric)<div><small>{{ __($metric) }}</small><span class="mock-line mock-line-strong"></span></div>@endforeach</div>
            <div class="mock-bars" aria-hidden="true">@foreach([62, 48, 80, 36, 70, 54] as $h)<span style="height: {{ $h }}%"></span>@endforeach</div>
            <div class="mock-platforms">@foreach(['Facebook', 'Instagram', 'YouTube', 'TikTok', 'Snapchat', 'X', 'LinkedIn'] as $platform)<span class="feature-platform-icon feature-platform-{{ strtolower($platform) }}" role="img" aria-label="{{ $platform }}" title="{{ $platform }}">@include('front.partials.social-brand-icon', ['platform' => $platform])</span>@endforeach</div>
        </div>
        @break
    @case('crm')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-green">@include('front.partials.home-icon', ['icon' => 'contacts'])</span><div><strong>{{ __('Your pipeline at a glance.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="mock-pipeline">
            @foreach([['New', ['hot', 'warm']], ['Qualified', ['warm']], ['Proposal', ['hot', 'cold']], ['Won', ['hot']]] as [$stage, $cards])
            <div class="mock-stage"><strong>{{ __($stage) }}</strong>@foreach($cards as $score)<div class="mock-deal"><span class="mock-line"></span><span class="mock-line mock-line-short"></span><em class="mock-score mock-score-{{ $score }}">{{ __(ucfirst($score)) }}</em></div>@endforeach</div>
            @endforeach
        </div>
        @break
    @case('email')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'mail'])</span><div><strong>{{ __('Design it. Send it. Measure it.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="mock-card mock-email">
            <div class="mock-email-head"><span class="mock-dot"></span><span class="mock-line mock-line-short"></span></div>
            <div class="mock-email-hero" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'spark'])</div>
            <span class="mock-line"></span><span class="mock-line"></span><span class="mock-line mock-line-short"></span>
            <span class="mock-button">{{ __('Shop the offer') }}</span>
        </div>
        <div class="mock-chips"><span>{{ __('Delivered') }}</span><span>{{ __('Opened') }}</span><span>{{ __('Clicked') }}</span></div>
        @break
    @case('agent')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-purple">@include('front.partials.home-icon', ['icon' => 'bot'])</span><div><strong>{{ __('Answers from your own FAQs.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="mock-chat">
            <div class="mock-bubble mock-bubble-in">{{ __('What time do you open on Friday?') }}</div>
            <div class="mock-match"><span>@include('front.partials.home-icon', ['icon' => 'document'])</span><div><small>{{ __('Matched FAQ') }}</small><strong>{{ __('Opening hours') }}</strong></div><em>{{ __('High confidence') }}</em></div>
            <div class="mock-bubble mock-bubble-out">{{ __('Your published answer, sent word for word.') }}</div>
        </div>
        <p class="feature-preview-note">{{ __('Below your thresholds, the agent only suggests or leaves the message to your team.') }}</p>
        @break
    @case('google')
        <div class="feature-preview-heading"><span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'globe'])</span><div><strong>{{ __('Your Google presence, together.') }}</strong><small>{{ __('Illustrative workspace preview') }}</small></div></div>
        <div class="mock-google">
            @foreach([['chart', 'Google Analytics 4', 'Traffic and engagement'], ['globe', 'Search Console', 'Clicks, impressions and position'], ['megaphone', 'Google Ads', 'Campaign results'], ['browser', 'Website speed', 'Mobile and desktop'], ['building', 'Business Profile', 'Updates and posts']] as [$icon, $name, $hint])
            <div class="mock-google-row"><span class="theme-icon theme-icon-{{ ['blue', 'green', 'pink', 'purple', 'blue'][$loop->index] }}">@include('front.partials.home-icon', ['icon' => $icon])</span><div><strong>{{ __($name) }}</strong><small>{{ __($hint) }}</small></div><span class="mock-line mock-line-short"></span></div>
            @endforeach
        </div>
        @break
@endswitch
