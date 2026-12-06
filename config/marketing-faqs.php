<?php

// FAQs for marketing pages that don't carry their own in
// marketing-products / marketing-solutions. Strings are English
// translation keys (lang/ar.json holds the Arabic). The page renders them
// visibly and MarketingSeo::faqs() emits the same items as FAQPage
// JSON-LD, so only add answers that are true for the product today.
// 'link' is optional and only rendered on the page.
return [
    'home' => [
        ['question' => 'What is Socialeaz?', 'answer' => 'Socialeaz is an all-in-one business growth platform. It brings social media publishing and engagement, advertising, CRM, email marketing, an AI business agent and Google tools into one workspace.'],
        ['question' => 'Is there a free trial?', 'answer' => 'Yes. Try Socialeaz free for 14 days, then choose the plan that fits your business.'],
        ['question' => 'Which platforms can I connect?', 'answer' => 'Facebook, Instagram, Threads, TikTok, X, LinkedIn, YouTube, Pinterest, Snapchat and Google Business Profile, messaging channels such as WhatsApp Business and Telegram, ad accounts on the major ad platforms, and Google Analytics and Search Console.'],
        ['question' => 'Can I manage several brands or clients?', 'answer' => 'Yes. Each brand or client can have its own workspace, and team members get a role and module access in each workspace. The number of workspaces depends on your plan.'],
        ['question' => 'Does the AI reply to my customers on its own?', 'answer' => 'Only if you allow it. The AI business agent replies with your own published FAQs, word for word, when it is confident enough. Otherwise it suggests an answer or leaves the message to your team.'],
        ['question' => 'How can I pay?', 'answer' => 'Pay monthly or yearly by Visa or Mastercard, Tamara or Tabby. Prices are in Saudi riyals.'],
    ],
    'contact' => [
        ['question' => 'How do I contact support?', 'answer' => 'Sign in and open a support ticket to keep your request and replies in one place. You can also contact us by email.'],
        ['question' => 'Where can I compare subscription plans?', 'answer' => 'Visit our pricing page to compare features and monthly or yearly billing.', 'link' => ['route' => 'pricing', 'label' => 'Compare plans']],
        ['question' => 'What should I include in a support request?', 'answer' => 'Describe what you were trying to do, what happened and the affected channel. Include a screenshot if helpful, and keep passwords and payment details private.'],
        // TODO(content): add answered questions here to deepen the thin /ar/contact page.
    ],
];
