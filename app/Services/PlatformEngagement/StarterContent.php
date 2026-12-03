<?php

namespace App\Services\PlatformEngagement;

/**
 * The categories, templates and (draft) campaigns Platform Engagement starts with.
 * Used by the seed migration and the tests, so both use exactly the same content.
 * Figures come only from the recipient's own accounts; blocks with no data are hidden (show_if).
 */
class StarterContent
{
    public static function categories(): array
    {
        $c = fn ($key, $en, $ar, $den, $dar, $basis, $sort) => [
            'key' => $key, 'name_en' => $en, 'name_ar' => $ar, 'description_en' => $den, 'description_ar' => $dar,
            'consent_basis' => $basis, 'is_active' => true, 'sort_order' => $sort,
        ];

        return [
            $c('weekly_growth', 'Weekly growth tips', 'نصائح النمو الأسبوعية', 'A short weekly email with your activity and ideas for the week.', 'رسالة أسبوعية قصيرة بنشاطك وأفكار للأسبوع.', 'opt_out', 10),
            $c('monthly_report', 'Monthly kickoff', 'بداية الشهر', 'A start-of-month email with last month\'s activity and a plan for the new month.', 'رسالة بداية الشهر بنشاط الشهر الماضي وخطة للشهر الجديد.', 'opt_out', 20),
            $c('product_updates', 'Product updates', 'تحديثات المنتج', 'New Socialeaz features and improvements.', 'ميزات وتحسينات جديدة في Socialeaz.', 'opt_in', 30),
            $c('business_tips', 'Business tips', 'نصائح الأعمال', 'Practical ideas to grow your business on social media.', 'أفكار عملية لتنمية نشاطك على وسائل التواصل.', 'opt_in', 40),
            $c('educational', 'Guides and webinars', 'أدلة وندوات', 'How-to guides, tutorials and webinar invitations.', 'أدلة تعليمية ودروس ودعوات للندوات.', 'opt_in', 50),
            $c('announcements', 'Announcements', 'الإعلانات', 'Important news about Socialeaz.', 'أخبار مهمة عن Socialeaz.', 'opt_in', 60),
            $c('promotions', 'Offers and promotions', 'العروض', 'Discounts and special offers.', 'الخصومات والعروض الخاصة.', 'opt_in', 70),
            $c('custom', 'Other updates', 'تحديثات أخرى', 'Occasional updates that don\'t fit another category.', 'تحديثات متفرقة لا تندرج تحت فئة أخرى.', 'opt_in', 80),
        ];
    }

    /** key => [name, description, category, schedule, content per locale] */
    public static function templates(): array
    {
        return [
            'weekly_growth' => [
                'name' => 'Weekly Growth', 'description' => 'Sunday email: last week\'s posts, what is scheduled, and a tip.',
                'category' => 'weekly_growth', 'campaign' => 'Weekly Growth (Sunday)',
                'schedule' => ['type' => 'weekly', 'days' => [0], 'time' => '09:00'],
                'content' => ['en' => self::weeklyEn(), 'ar' => self::weeklyAr()],
            ],
            'monthly_kickoff' => [
                'name' => 'Monthly Kickoff', 'description' => '1st of the month: last month\'s posts and a plan for the new month.',
                'category' => 'monthly_report', 'campaign' => 'Monthly Kickoff (1st of the month)',
                'schedule' => ['type' => 'monthly', 'day' => 'first', 'time' => '09:00'],
                'content' => ['en' => self::monthlyEn(), 'ar' => self::monthlyAr()],
            ],
        ];
    }

    private static function weeklyEn(): array
    {
        return [
            'subject' => 'Your week ahead on {{ application_name }}, {{ first_name }}',
            'preheader' => 'What you published last week and what is coming up.',
            'heading' => 'Plan a strong week, {{ first_name }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'Hi {{ first_name }}, here is a quick look at your social media this week.'],
                ['type' => 'card', 'rows' => [['label' => 'Posts published (last 7 days)', 'value' => '{{ posts_published_last_7_days }}'], ['label' => 'Posts scheduled (next 7 days)', 'value' => '{{ scheduled_posts_next_7_days }}']],
                    'show_if' => ['var' => 'posts_published_last_7_days', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => 'Nothing is scheduled for the next 7 days yet. Planning a few posts now keeps your audience engaged all week.',
                    'show_if' => ['var' => 'scheduled_posts_next_7_days', 'op' => 'empty', 'value' => '']],
                ['type' => 'text', 'text' => '**Tip of the week:** post when your audience is online, and reuse your best post in a new format (a short video or a carousel).'],
            ],
            'cta_text' => 'Plan this week\'s posts', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function weeklyAr(): array
    {
        return [
            'subject' => 'أسبوعك القادم على {{ application_name }} يا {{ first_name }}',
            'preheader' => 'ما نشرته الأسبوع الماضي وما هو قادم.',
            'heading' => 'خطط لأسبوع قوي يا {{ first_name }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'مرحبًا {{ first_name }}، إليك نظرة سريعة على حساباتك هذا الأسبوع.'],
                ['type' => 'card', 'rows' => [['label' => 'المنشورات المنشورة (آخر 7 أيام)', 'value' => '{{ posts_published_last_7_days }}'], ['label' => 'المنشورات المجدولة (7 أيام قادمة)', 'value' => '{{ scheduled_posts_next_7_days }}']],
                    'show_if' => ['var' => 'posts_published_last_7_days', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => 'لا توجد منشورات مجدولة للأيام السبعة القادمة بعد. جدولة بعض المنشورات الآن تبقي جمهورك متفاعلًا طوال الأسبوع.',
                    'show_if' => ['var' => 'scheduled_posts_next_7_days', 'op' => 'empty', 'value' => '']],
                ['type' => 'text', 'text' => '**نصيحة الأسبوع:** انشر عندما يكون جمهورك متصلًا، وأعد استخدام أفضل منشوراتك بصيغة جديدة (فيديو قصير أو منشور دوّار).'],
            ],
            'cta_text' => 'خطط لمنشورات الأسبوع', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function monthlyEn(): array
    {
        return [
            'subject' => 'Welcome to {{ current_month }}, {{ first_name }}: your monthly kickoff',
            'preheader' => 'A look back at {{ previous_month }} and a plan for {{ current_month }}.',
            'heading' => 'A fresh start for {{ current_month }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'Hi {{ first_name }}, a new month is a good moment to plan your content.'],
                ['type' => 'card', 'rows' => [['label' => 'Posts published in {{ previous_month }}', 'value' => '{{ posts_published_last_month }}']],
                    'show_if' => ['var' => 'posts_published_last_month', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => '**Three ideas for {{ current_month }}:**
1. Pick 2-3 themes for the month and plan one post per theme each week.
2. Schedule your posts in advance so you stay consistent.
3. Check what worked best last month and do more of it.'],
            ],
            'cta_text' => 'Plan {{ current_month }}', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function monthlyAr(): array
    {
        return [
            'subject' => 'أهلًا بشهر {{ current_month }} يا {{ first_name }}: بداية الشهر',
            'preheader' => 'نظرة على {{ previous_month }} وخطة لشهر {{ current_month }}.',
            'heading' => 'بداية جديدة لشهر {{ current_month }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'مرحبًا {{ first_name }}، بداية الشهر فرصة جيدة لتخطيط محتواك.'],
                ['type' => 'card', 'rows' => [['label' => 'المنشورات المنشورة في {{ previous_month }}', 'value' => '{{ posts_published_last_month }}']],
                    'show_if' => ['var' => 'posts_published_last_month', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => '**ثلاث أفكار لشهر {{ current_month }}:**
1. اختر موضوعين أو ثلاثة للشهر وخطط لمنشور لكل موضوع أسبوعيًا.
2. جدول منشوراتك مسبقًا لتحافظ على الاستمرارية.
3. راجع ما نجح أكثر الشهر الماضي وكرّره.'],
            ],
            'cta_text' => 'خطط لشهر {{ current_month }}', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }
}
