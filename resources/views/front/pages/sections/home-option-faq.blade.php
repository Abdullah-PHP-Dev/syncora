@php
    $faqCopy = fn ($key) => __('home_option_one.'.$key);
    $trialAnswer = match (true) {
        !$trial => $faqCopy('faq_trial_unavailable'),
        (bool) $trialDays => __('Yes. :plan gives you :days days to explore your workspace. See the plan card for included features.', ['plan' => $trial->name, 'days' => $trialDays]),
        default => __('Yes. Start with :plan and explore the features listed in its plan card.', ['plan' => $trial->name]),
    };
    $faqColumns = [
        [
            [$faqCopy('about_question'), $faqCopy('about_answer'), null],
            [$faqCopy('channels_question'), $faqCopy('channels_answer'), ['#channels', $faqCopy('platforms')]],
            [$faqCopy('agent_question'), $faqCopy('agent_answer'), null],
        ],
        [
            [$faqCopy('faq_trial_question'), $trialAnswer, $trial ? null : [route('pricing'), __('Pricing')]],
            [$faqCopy('brands_question'), $faqCopy('brands_answer'), null],
            [$faqCopy('plans_question'), $faqCopy('plans_answer'), [route('pricing'), __('Compare all features')]],
        ],
    ];
@endphp

<section class="home-option-section home-option-faq" id="home-option-faq" aria-labelledby="option-faq-title">
    <header class="home-option-faq-header">
        <p class="home-option-faq-label">{{ $faqCopy('faq') }}</p>
        <h2 id="option-faq-title">{{ $faqCopy('faq_title') }}</h2>
        <p>{{ $faqCopy('faq_intro') }}</p>
    </header>

    <div class="home-option-faq-grid">
        @foreach ($faqColumns as $column)
            <div class="home-option-faq-column">
                @foreach ($column as [$question, $answer, $link])
                    <details>
                        <summary>
                            <span>{{ $question }}</span>
                            <span class="home-option-faq-toggle" aria-hidden="true"></span>
                        </summary>
                        <p class="home-option-faq-answer">
                            {{ $answer }}
                            @if ($link)
                                <a href="{{ $link[0] }}">{{ $link[1] }}</a>
                            @endif
                        </p>
                    </details>
                @endforeach
            </div>
        @endforeach
    </div>

    <div class="home-option-faq-support">
        <div>
            <h3>{{ $faqCopy('faq_support_title') }}</h3>
            <p>{{ $faqCopy('faq_support_intro') }}</p>
        </div>
        <a class="theme-button theme-button-primary home-option-faq-contact" href="{{ route('contact') }}">
            {{ $faqCopy('faq_support_cta') }} <span aria-hidden="true">→</span>
        </a>
    </div>
</section>
