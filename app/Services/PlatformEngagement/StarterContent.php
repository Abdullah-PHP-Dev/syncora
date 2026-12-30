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
            $c('performance_report', 'Monthly performance report', 'تقرير الأداء الشهري', 'Your own figures for the previous month: posts, engagement and CRM.', 'أرقامك أنت للشهر الماضي: المنشورات والتفاعل وإدارة العملاء.', 'opt_out', 25),
            $c('product_updates', 'Product updates', 'تحديثات المنتج', 'New Socialeaz features and improvements.', 'ميزات وتحسينات جديدة في سوشيال إيز.', 'opt_in', 30),
            $c('business_tips', 'Business tips', 'نصائح الأعمال', 'Practical ideas to grow your business on social media.', 'أفكار عملية لتنمية نشاطك على وسائل التواصل.', 'opt_in', 40),
            $c('educational', 'Guides and webinars', 'أدلة وندوات', 'How-to guides, tutorials and webinar invitations.', 'أدلة تعليمية ودروس ودعوات للندوات.', 'opt_in', 50),
            $c('announcements', 'Announcements', 'الإعلانات', 'Important news about Socialeaz.', 'أخبار مهمة عن سوشيال إيز.', 'opt_in', 60),
            $c('promotions', 'Offers and promotions', 'العروض', 'Discounts and special offers.', 'الخصومات والعروض الخاصة.', 'opt_in', 70),
            // Phase 4 lifecycle emails (both consent "opt_out": about the subscriber's own account; an admin can change it).
            $c('reengagement', 'Getting back on track', 'العودة إلى المسار', 'A reminder with a next step when you haven\'t used Socialeaz for a while.', 'تذكير مع خطوة تالية عندما لا تستخدم سوشيال إيز لفترة.', 'opt_out', 26),
            $c('plan_recommendations', 'Plan recommendations', 'توصيات الباقات', 'Suggestions about the plan that fits how you use Socialeaz.', 'اقتراحات حول الباقة المناسبة لطريقة استخدامك لسوشيال إيز.', 'opt_out', 27),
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
            // Phase 2. On the 3rd: the platforms have had time to sync last month's figures, and it
            // doesn't compete with the Kickoff (1st) for the one-email-a-day limit.
            'performance_summary' => [
                'name' => 'Monthly Business Performance Summary', 'description' => '3rd of the month: the recipient\'s own figures for the previous month.',
                'category' => 'performance_report', 'campaign' => 'Monthly Business Performance Summary',
                'schedule' => ['type' => 'monthly', 'day' => 3, 'time' => '10:00'],
                'campaign_fields' => ['report_period' => 'previous_month', 'skip_without_data' => ['posts_published', 'scheduled_posts', 'crm_updates']],
                'content' => ['en' => self::summaryEn(), 'ar' => self::summaryAr()],
            ],
            // Phase 4. Lifecycle-triggered, checked every day at 10:00; each person once per stage.
            're_engagement' => [
                'name' => 'Re-engagement', 'description' => 'For people who haven\'t used Socialeaz for a while: their own figures and one next step.',
                'category' => 'reengagement',
                'campaigns' => array_map(fn ($days) => [
                    'name' => "Re-engagement: inactive {$days} days", 'schedule' => ['type' => 'weekly', 'days' => [0, 1, 2, 3, 4, 5, 6], 'time' => '10:00'],
                    'fields' => ['trigger' => ['type' => 'inactive', 'days' => $days, 'window' => 7], 'report_period' => 'previous_30_days'],
                ], [7, 15, 30]),
                'content' => ['en' => self::reengagementEn(), 'ar' => self::reengagementAr()],
            ],
            'upgrade_recommendation' => [
                'name' => 'Upgrade Recommendation', 'description' => 'Active owners on a free plan: what they did in the last 30 days and a link to compare plans.',
                'category' => 'plan_recommendations',
                'campaigns' => [[
                    'name' => 'Upgrade recommendation (free plan)', 'schedule' => ['type' => 'weekly', 'days' => [0, 1, 2, 3, 4, 5, 6], 'time' => '10:00'],
                    'audience' => ['plan' => 'free'],
                    'fields' => ['trigger' => ['type' => 'upgrade', 'after_days' => 14], 'report_period' => 'previous_30_days'],
                ]],
                'content' => ['en' => self::upgradeEn(), 'ar' => self::upgradeAr()],
            ],
        ];
    }

    private static function reengagementEn(): array
    {
        return [
            'subject' => '{{ first_name }}, pick up where you left off',
            'preheader' => 'One next step to get going again on {{ application_name }}.',
            'heading' => 'Pick up where you left off',
            'blocks' => [
                ['type' => 'text', 'text' => 'Hi {{ first_name }}, it has been {{ days_inactive }} days since you last used {{ application_name }}.', 'show_if' => ['var' => 'days_inactive', 'op' => 'filled', 'value' => '']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'Posts published (last 30 days)', 'value' => '{{ posts_published }}'],
                    ['label' => 'Posts scheduled', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'Connected accounts', 'value' => '{{ connected_accounts }}'],
                    ['label' => 'Open deals', 'value' => '{{ open_deals }}'],
                ]],
                ['type' => 'heading', 'text' => 'Your next step'],
                ['type' => 'text', 'text' => '{{ recommendation }}'],
            ],
            'cta_text' => 'Open your dashboard', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function reengagementAr(): array
    {
        return [
            'subject' => '{{ first_name }}، أكمل من حيث توقفت',
            'preheader' => 'خطوة تالية واحدة للعودة إلى {{ application_name }}.',
            'heading' => 'أكمل من حيث توقفت',
            'blocks' => [
                ['type' => 'text', 'text' => 'مرحبًا {{ first_name }}، مرّ {{ days_inactive }} يومًا منذ آخر استخدام لك لـ {{ application_name }}.', 'show_if' => ['var' => 'days_inactive', 'op' => 'filled', 'value' => '']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'المنشورات المنشورة (آخر 30 يومًا)', 'value' => '{{ posts_published }}'],
                    ['label' => 'المنشورات المجدولة', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'الحسابات المتصلة', 'value' => '{{ connected_accounts }}'],
                    ['label' => 'الصفقات المفتوحة', 'value' => '{{ open_deals }}'],
                ]],
                ['type' => 'heading', 'text' => 'خطوتك التالية'],
                ['type' => 'text', 'text' => '{{ recommendation }}'],
            ],
            'cta_text' => 'افتح لوحة التحكم', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function upgradeEn(): array
    {
        return [
            'subject' => 'Is it time for a bigger plan, {{ first_name }}?',
            'preheader' => 'What you did on {{ application_name }} in the last 30 days.',
            'heading' => 'You\'re making good use of {{ application_name }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'Hi {{ first_name }}, you have been active on the {{ subscription_plan }} plan. Here is what you did in the last 30 days:'],
                ['type' => 'card', 'rows' => [
                    ['label' => 'Posts published', 'value' => '{{ posts_published }}'],
                    ['label' => 'Posts scheduled', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'Connected accounts', 'value' => '{{ connected_accounts }}'],
                    ['label' => 'New leads', 'value' => '{{ leads_generated }}'],
                ]],
                ['type' => 'text', 'text' => '{{ recommendation }}'],
                ['type' => 'text', 'text' => 'Compare the plans to see which one fits how you work now.'],
            ],
            'cta_text' => 'Compare plans', 'cta_url' => '{{ plans_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function upgradeAr(): array
    {
        return [
            'subject' => 'هل حان وقت باقة أكبر يا {{ first_name }}؟',
            'preheader' => 'ما أنجزته على {{ application_name }} في آخر 30 يومًا.',
            'heading' => 'أنت تستفيد جيدًا من {{ application_name }}',
            'blocks' => [
                ['type' => 'text', 'text' => 'مرحبًا {{ first_name }}، كنت نشطًا على باقة {{ subscription_plan }}. إليك ما أنجزته في آخر 30 يومًا:'],
                ['type' => 'card', 'rows' => [
                    ['label' => 'المنشورات المنشورة', 'value' => '{{ posts_published }}'],
                    ['label' => 'المنشورات المجدولة', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'الحسابات المتصلة', 'value' => '{{ connected_accounts }}'],
                    ['label' => 'العملاء المحتملون الجدد', 'value' => '{{ leads_generated }}'],
                ]],
                ['type' => 'text', 'text' => '{{ recommendation }}'],
                ['type' => 'text', 'text' => 'قارن الباقات لترى أيها يناسب طريقة عملك الآن.'],
            ],
            'cta_text' => 'قارن الباقات', 'cta_url' => '{{ plans_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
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

    private static function summaryEn(): array
    {
        return [
            'subject' => 'Your {{ report_period_label }} performance summary, {{ first_name }}',
            'preheader' => 'Your posts, engagement and CRM results for {{ report_period_label }}.',
            'heading' => '{{ report_period_label }} at a glance',
            'blocks' => [
                ['type' => 'text', 'text' => 'Hi {{ first_name }}, here is how your business did on {{ application_name }} in {{ report_period_label }}. Every figure comes from your own accounts.'],
                ['type' => 'heading', 'text' => 'Publishing', 'show_if' => ['var' => 'posts_published', 'op' => 'gt', 'value' => '0']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'Posts published', 'value' => '{{ posts_published }}'],
                    ['label' => 'Engagements (likes, comments, shares, saves)', 'value' => '{{ total_engagements }}'],
                    ['label' => 'Views', 'value' => '{{ total_views }}'],
                    ['label' => 'Reach', 'value' => '{{ total_reach }}'],
                ], 'show_if' => ['var' => 'posts_published', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => 'You didn\'t publish anything in {{ report_period_label }}. Accounts that post every week grow faster - plan a few posts for this month.',
                    'show_if' => ['var' => 'posts_published', 'op' => 'empty', 'value' => '']],
                ['type' => 'heading', 'text' => 'Customers and sales', 'show_if' => ['var' => 'crm_updates', 'op' => 'gt', 'value' => '0']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'New leads', 'value' => '{{ leads_generated }}'],
                    ['label' => 'Deals created', 'value' => '{{ deals_created }}'],
                    ['label' => 'Deals won', 'value' => '{{ deals_won }}'],
                    ['label' => 'Value won', 'value' => '{{ deals_won_value }}'],
                    ['label' => 'Activities completed', 'value' => '{{ crm_activities_completed }}'],
                ], 'show_if' => ['var' => 'crm_updates', 'op' => 'gt', 'value' => '0']],
                ['type' => 'heading', 'text' => 'Coming up'],
                ['type' => 'card', 'rows' => [
                    ['label' => 'Posts scheduled', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'Open deals', 'value' => '{{ open_deals }}'],
                    ['label' => 'CRM tasks due this week', 'value' => '{{ crm_tasks_due }}'],
                    ['label' => 'Connected accounts', 'value' => '{{ connected_accounts }}'],
                ]],
                ['type' => 'text', 'text' => 'Nothing is scheduled yet. A content plan for the month keeps your audience engaged.',
                    'show_if' => ['var' => 'scheduled_posts', 'op' => 'empty', 'value' => '']],
            ],
            'cta_text' => 'Open your dashboard', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    private static function summaryAr(): array
    {
        return [
            'subject' => 'ملخص أدائك لشهر {{ report_period_label }} يا {{ first_name }}',
            'preheader' => 'منشوراتك وتفاعلك ونتائج إدارة العملاء لشهر {{ report_period_label }}.',
            'heading' => '{{ report_period_label }} في لمحة',
            'blocks' => [
                ['type' => 'text', 'text' => 'مرحبًا {{ first_name }}، إليك أداء نشاطك على {{ application_name }} في {{ report_period_label }}. كل الأرقام من حساباتك أنت.'],
                ['type' => 'heading', 'text' => 'النشر', 'show_if' => ['var' => 'posts_published', 'op' => 'gt', 'value' => '0']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'المنشورات المنشورة', 'value' => '{{ posts_published }}'],
                    ['label' => 'التفاعلات (إعجابات وتعليقات ومشاركات وحفظ)', 'value' => '{{ total_engagements }}'],
                    ['label' => 'المشاهدات', 'value' => '{{ total_views }}'],
                    ['label' => 'الوصول', 'value' => '{{ total_reach }}'],
                ], 'show_if' => ['var' => 'posts_published', 'op' => 'gt', 'value' => '0']],
                ['type' => 'text', 'text' => 'لم تنشر أي شيء في {{ report_period_label }}. الحسابات التي تنشر أسبوعيًا تنمو أسرع - خطط لبعض المنشورات هذا الشهر.',
                    'show_if' => ['var' => 'posts_published', 'op' => 'empty', 'value' => '']],
                ['type' => 'heading', 'text' => 'العملاء والمبيعات', 'show_if' => ['var' => 'crm_updates', 'op' => 'gt', 'value' => '0']],
                ['type' => 'card', 'rows' => [
                    ['label' => 'العملاء المحتملون الجدد', 'value' => '{{ leads_generated }}'],
                    ['label' => 'الصفقات الجديدة', 'value' => '{{ deals_created }}'],
                    ['label' => 'الصفقات المكسوبة', 'value' => '{{ deals_won }}'],
                    ['label' => 'قيمة الصفقات المكسوبة', 'value' => '{{ deals_won_value }}'],
                    ['label' => 'الأنشطة المنجزة', 'value' => '{{ crm_activities_completed }}'],
                ], 'show_if' => ['var' => 'crm_updates', 'op' => 'gt', 'value' => '0']],
                ['type' => 'heading', 'text' => 'القادم'],
                ['type' => 'card', 'rows' => [
                    ['label' => 'المنشورات المجدولة', 'value' => '{{ scheduled_posts }}'],
                    ['label' => 'الصفقات المفتوحة', 'value' => '{{ open_deals }}'],
                    ['label' => 'مهام إدارة العملاء المستحقة هذا الأسبوع', 'value' => '{{ crm_tasks_due }}'],
                    ['label' => 'الحسابات المتصلة', 'value' => '{{ connected_accounts }}'],
                ]],
                ['type' => 'text', 'text' => 'لا توجد منشورات مجدولة بعد. خطة محتوى للشهر تبقي جمهورك متفاعلًا.',
                    'show_if' => ['var' => 'scheduled_posts', 'op' => 'empty', 'value' => '']],
            ],
            'cta_text' => 'افتح لوحة التحكم', 'cta_url' => '{{ dashboard_url }}',
            'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    /**
     * Inserts what is missing (categories, templates with published EN + AR, DRAFT campaigns) and
     * keeps everything that exists: safe to run again, never overwrites an administrator's edits.
     */
    public static function install(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('engagement_categories') || ! \Illuminate\Support\Facades\Schema::hasTable('engagement_campaigns')) {
            return;
        }
        $db = fn (string $table) => \Illuminate\Support\Facades\DB::table($table);
        $hasColumn = fn (string $column) => \Illuminate\Support\Facades\Schema::hasColumn('engagement_campaigns', $column);
        $now = now();

        foreach (self::categories() as $category) {
            if (! $db('engagement_categories')->where('key', $category['key'])->exists()) {
                $db('engagement_categories')->insert($category + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        $templates = app(EngagementTemplates::class);
        foreach (self::templates() as $starter) {
            $templateId = $db('engagement_templates')->where('name', $starter['name'])->value('id');
            if (! $templateId) {
                $templateId = $db('engagement_templates')->insertGetId(['name' => $starter['name'], 'description' => $starter['description'], 'created_at' => $now, 'updated_at' => $now]);
                foreach ($starter['content'] as $locale => $content) {
                    $content = json_encode($templates->validate($content), JSON_UNESCAPED_UNICODE); // same checks as the editor
                    $contentId = $db('engagement_template_contents')->insertGetId([
                        'engagement_template_id' => $templateId, 'locale' => $locale, 'content' => $content,
                        'version' => 1, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $db('engagement_template_versions')->insert(['engagement_template_content_id' => $contentId, 'version' => 1, 'action' => 'published', 'content' => $content, 'created_at' => $now]);
                }
            }

            // One campaign per starter, or several sharing the template (the lifecycle stages).
            $campaigns = $starter['campaigns'] ?? [['name' => $starter['campaign'], 'schedule' => $starter['schedule'], 'fields' => $starter['campaign_fields'] ?? []]];
            foreach ($campaigns as $campaign) {
                // Columns from later phases are filled in only once they exist.
                $fields = array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, array_filter($campaign['fields'] ?? [], fn ($k) => $hasColumn($k), ARRAY_FILTER_USE_KEY));
                if (isset($campaign['fields']['trigger']) && ! $hasColumn('trigger')) {
                    continue; // a lifecycle campaign without its trigger would email everyone
                }
                $existing = $db('engagement_campaigns')->where('name', $campaign['name'])->first();
                if (! $existing) {
                    $db('engagement_campaigns')->insert($fields + [
                        'name' => $campaign['name'], 'description' => $starter['description'],
                        'engagement_category_id' => $db('engagement_categories')->where('key', $starter['category'])->value('id'),
                        'engagement_template_id' => $templateId, 'status' => 'draft', 'recipient_mode' => 'owners',
                        'audience' => json_encode($campaign['audience'] ?? ['plan' => 'all']), 'schedule' => json_encode($campaign['schedule']),
                        'timezone' => config('engagement.defaults.timezone', 'Asia/Riyadh'), 'send_mode' => 'campaign_time', 'default_locale' => 'en',
                        'catch_up_hours' => (int) config('engagement.defaults.catch_up_hours', 6), 'created_at' => $now, 'updated_at' => $now,
                    ]);
                } elseif ($existing->status === 'draft') {
                    // A starter draft gets back settings a rollback removed (above all its trigger:
                    // without it a lifecycle campaign would reach everyone). Set values are kept.
                    $missing = array_filter($fields, fn ($value, $column) => $existing->{$column} === null, ARRAY_FILTER_USE_BOTH);
                    if ($missing) {
                        $db('engagement_campaigns')->where('id', $existing->id)->update($missing);
                    }
                }
            }
        }
    }
}
