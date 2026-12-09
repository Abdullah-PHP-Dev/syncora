<?php

$product = static function (array $title, array $headline, array $accent, array $description, string $icon, string $color, array $features): array {
    return [
        'title' => $title,
        'headline' => $headline,
        'accent' => $accent,
        'description' => $description,
        'icon' => $icon,
        'color' => $color,
        'visual' => 'business',
        'features' => array_map(
            static fn (array $feature) => ['icon' => $feature[0], 'title' => $feature[1], 'text' => $feature[2]],
            $features,
        ),
    ];
};

return [
    'advertising-management' => $product(
        ['en' => 'Advertising Management', 'ar' => 'إدارة الإعلانات'],
        ['en' => 'See your campaigns', 'ar' => 'تابع حملاتك'],
        ['en' => 'and what they spend.', 'ar' => 'واعرف إنفاقها.'],
        ['en' => 'Review campaigns and actual spend across connected ad accounts in your Socialeaz workspace.', 'ar' => 'راجع الحملات والإنفاق الفعلي عبر حسابات الإعلانات المتصلة في مساحة عمل سوشيال إيز.'],
        'chart', 'pink',
        [
            ['link', ['en' => 'Connected ad accounts', 'ar' => 'حسابات الإعلانات المتصلة'], ['en' => 'Bring supported ad accounts into your workspace.', 'ar' => 'اربط حسابات الإعلانات المدعومة بمساحة عملك.']],
            ['browser', ['en' => 'Campaign overview', 'ar' => 'نظرة عامة على الحملات'], ['en' => 'Review campaigns from the ad accounts you connect.', 'ar' => 'راجع حملات الحسابات الإعلانية التي تربطها.']],
            ['chart', ['en' => 'Actual spend', 'ar' => 'الإنفاق الفعلي'], ['en' => 'See how much your connected campaigns have spent.', 'ar' => 'اطّلع على إنفاق حملاتك المتصلة.']],
        ],
    ),
    'crm-sales' => $product(
        ['en' => 'CRM & Sales', 'ar' => 'إدارة العملاء والمبيعات'],
        ['en' => 'Keep your pipeline', 'ar' => 'تابع مسار مبيعاتك'],
        ['en' => 'and follow-ups together.', 'ar' => 'ومتابعاتك في مكان واحد.'],
        ['en' => 'Manage contacts, leads, deals, and follow-ups in one Socialeaz workspace.', 'ar' => 'أدر جهات الاتصال والعملاء المحتملين والصفقات والمتابعات في مساحة عمل واحدة.'],
        'team', 'green',
        [
            ['team', ['en' => 'Contacts and leads', 'ar' => 'جهات الاتصال والعملاء المحتملون'], ['en' => 'Organize contact details and track prospective customers.', 'ar' => 'نظّم بيانات جهات الاتصال وتابع العملاء المحتملين.']],
            ['chart', ['en' => 'Sales pipeline', 'ar' => 'مسار المبيعات'], ['en' => 'Track deal progress through your pipeline.', 'ar' => 'تابع تقدم الصفقات عبر مراحل المبيعات.']],
            ['calendar', ['en' => 'Follow-ups', 'ar' => 'المتابعات'], ['en' => 'Keep next actions together with the customer records they belong to.', 'ar' => 'احتفظ بالإجراءات التالية مع سجلات العملاء المرتبطة بها.']],
        ],
    ),
    'email-marketing' => $product(
        ['en' => 'Email Marketing', 'ar' => 'التسويق بالبريد الإلكتروني'],
        ['en' => 'Build email campaigns', 'ar' => 'أنشئ حملات البريد الإلكتروني'],
        ['en' => 'and measure the results.', 'ar' => 'وقِس نتائجها.'],
        ['en' => 'Design, schedule, and measure email campaigns from your Socialeaz workspace.', 'ar' => 'صمّم حملات البريد الإلكتروني وجدولها وقِس أداءها من مساحة عملك في سوشيال إيز.'],
        'document', 'blue',
        [
            ['document', ['en' => 'Campaign design', 'ar' => 'تصميم الحملات'], ['en' => 'Prepare campaign content and reuse email templates.', 'ar' => 'جهّز محتوى الحملات وأعد استخدام قوالب البريد الإلكتروني.']],
            ['calendar', ['en' => 'Scheduled sends', 'ar' => 'جدولة الإرسال'], ['en' => 'Choose when your campaign goes out.', 'ar' => 'اختر موعد إرسال حملتك.']],
            ['chart', ['en' => 'Campaign results', 'ar' => 'نتائج الحملات'], ['en' => 'Review campaign performance after sending.', 'ar' => 'راجع أداء الحملة بعد الإرسال.']],
        ],
    ),
    'ai-business-agent' => $product(
        ['en' => 'AI Business Agent', 'ar' => 'وكيل الأعمال بالذكاء الاصطناعي'],
        ['en' => 'Handle common questions', 'ar' => 'تعامل مع الأسئلة الشائعة'],
        ['en' => 'with answers you approve.', 'ar' => 'بإجابات تعتمدها بنفسك.'],
        ['en' => 'Use approved FAQ answers to respond to routine customer questions in your Socialeaz workspace.', 'ar' => 'استخدم إجابات الأسئلة الشائعة المعتمدة للرد على استفسارات العملاء المتكررة.'],
        'spark', 'purple',
        [
            ['document', ['en' => 'Frequently asked questions', 'ar' => 'الأسئلة الشائعة'], ['en' => 'Prepare answers for questions customers ask regularly.', 'ar' => 'جهّز إجابات للأسئلة التي يطرحها العملاء باستمرار.']],
            ['shield', ['en' => 'Approved answers', 'ar' => 'الإجابات المعتمدة'], ['en' => 'Review the answers your agent can use.', 'ar' => 'راجع الإجابات التي يمكن للوكيل استخدامها.']],
            ['team', ['en' => 'Customer questions', 'ar' => 'استفسارات العملاء'], ['en' => 'Use approved information to handle routine inquiries.', 'ar' => 'استخدم المعلومات المعتمدة للتعامل مع الاستفسارات المتكررة.']],
        ],
    ),
    'google-business-website-growth' => $product(
        ['en' => 'Google Business & Website Growth', 'ar' => 'الملف التجاري على Google ونمو الموقع'],
        ['en' => 'Understand your website', 'ar' => 'افهم أداء موقعك'],
        ['en' => 'and Google presence.', 'ar' => 'وحضورك على Google.'],
        ['en' => 'Review Analytics, Search Console, Google Ads, site speed, and Business Profile from your workspace.', 'ar' => 'راجع إحصاءات Google وSearch Console وإعلانات Google وسرعة الموقع والملف التجاري من مساحة عملك.'],
        'browser', 'blue',
        [
            ['chart', ['en' => 'Website and search performance', 'ar' => 'أداء الموقع والبحث'], ['en' => 'Review website activity and search performance with Analytics and Search Console.', 'ar' => 'راجع نشاط الموقع وأداء البحث باستخدام إحصاءات Google وSearch Console.']],
            ['browser', ['en' => 'Business Profile', 'ar' => 'الملف التجاري'], ['en' => 'Review profile performance and respond to reviews.', 'ar' => 'راجع أداء الملف التجاري وردّ على التقييمات.']],
            ['link', ['en' => 'Google Ads and site speed', 'ar' => 'إعلانات Google وسرعة الموقع'], ['en' => 'Review connected Google Ads data and check website speed.', 'ar' => 'راجع بيانات إعلانات Google المتصلة وافحص سرعة الموقع.']],
        ],
    ),
];
