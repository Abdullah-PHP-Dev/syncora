<?php

// Platform Engagement: Socialeaz's own scheduled emails to its subscribers (admin) and the public preference pages.
return [
    'title' => 'Platform Engagement',
    'intro' => 'Scheduled and recurring emails from Socialeaz to its subscribers. Separate from transactional emails (which are never affected) and from customers\' own Email Marketing.',
    'never' => 'Never',
    'copy_of' => 'Copy of :name',
    'hours' => '{0} No catch-up (on time only)|{1} :n hour|[2,*] :n hours',

    'nav' => ['overview' => 'Overview', 'campaigns' => 'Campaigns', 'templates' => 'Email templates', 'audience' => 'Audience & preferences', 'executions' => 'Run history', 'settings' => 'Settings'],

    'overview' => [
        'campaigns' => 'Campaigns', 'active' => 'Active campaigns', 'sent' => 'Sent (30 days)', 'queued' => 'Waiting to send',
        'failed' => 'Failed (30 days)', 'skipped' => 'Skipped (30 days)', 'delivered' => 'Delivered / opened',
        'delivered_hint' => 'Needs delivery events from the email provider (Phase 3). The current mail server does not report them.',
        'sent_hint' => '"Sent" means the mail server (:mailer) accepted the email. It does not confirm delivery to the inbox.',
        'upcoming' => 'Next runs', 'recent' => 'Latest runs', 'no_upcoming' => 'No active campaign is scheduled.', 'no_runs' => 'No runs yet.',
    ],

    'campaigns' => [
        'new' => 'New campaign', 'edit' => 'Edit :name', 'empty' => 'No campaigns yet.',
        'not_ready' => 'This campaign can\'t run yet:', 'not_active_hint' => 'Runs only while the campaign is active.',
        'test_hint' => 'Uses sample data (never a real customer\'s) and marks the subject as a test. Unsaved template drafts are included.',
    ],

    'columns' => [
        'name' => 'Name', 'category' => 'Category', 'audience' => 'Audience', 'schedule' => 'Schedule', 'last_run' => 'Last run', 'next_run' => 'Next run',
        'status' => 'Status', 'run' => 'Run', 'campaign' => 'Campaign', 'recipients' => 'Recipients', 'queued' => 'Waiting', 'sent' => 'Sent', 'failed' => 'Failed',
        'skipped' => 'Skipped', 'recipient' => 'Recipient', 'language' => 'Language', 'languages' => 'Languages', 'reason' => 'Reason', 'when' => 'When',
        'used_by' => 'Used by', 'consent' => 'Consent rule', 'choices' => 'Recorded choices',
    ],

    'filters' => ['search' => 'Search by name…', 'all_status' => 'All statuses', 'all_categories' => 'All categories', 'email' => 'Search by email…'],

    'statuses' => [
        'draft' => 'Draft', 'active' => 'Active', 'paused' => 'Paused', 'completed' => 'Completed', 'archived' => 'Archived', 'inactive' => 'Inactive',
        'pending' => 'Starting', 'resolving' => 'Finding recipients', 'sending' => 'Sending', 'failed' => 'Failed', 'missed' => 'Missed',
        'queued' => 'Waiting', 'sent' => 'Sent', 'skipped' => 'Skipped',
    ],
    'triggers' => ['schedule' => 'Scheduled', 'manual' => 'Run now'],
    'consent' => ['opt_out' => 'Everyone unless they unsubscribe', 'opt_in' => 'Only people who agreed'],
    'recipient_modes' => ['owners' => 'Account owners', 'owners_and_team' => 'Account owners and their team members'],
    'send_modes' => ['campaign_time' => 'At this time in the campaign timezone', 'recipient_local' => 'At this time in each person\'s own timezone'],
    'plan_status' => ['active' => 'Active', 'trial' => 'Trial', 'expired' => 'Expired', 'none' => 'No plan'],

    'audience' => [
        'intro' => 'Each category is a separate subscription: people can leave one and keep the others. Transactional emails ignore these choices.',
        'categories' => 'Categories', 'new_category' => 'New category',
        'consent_hint' => '"Only people who agreed" reaches people who said yes to the category or ticked "marketing emails" in their notification settings. An unsubscribe always wins.',
        'choice_counts' => ':yes subscribed · :no unsubscribed',
        'suppressions' => 'Suppression list', 'suppress' => 'Block address', 'unsuppress' => 'Remove', 'no_suppressions' => 'No blocked addresses.',
        'suppressions_hint' => 'Addresses here never receive platform email (engagement or notifications): bounces, complaints or manual blocks.',
        'active_within' => 'active in the last :days days', 'inactive_for' => 'inactive for :days+ days',
        'plans' => ['all' => 'All eligible subscribers', 'paid' => 'Paid plans', 'free' => 'Free plan', 'trial' => 'Trials', 'plans' => 'Specific plans', 'no_active_plan' => 'No active plan (expired)'],
    ],

    'form' => [
        'sections' => 'Sections', 'steps' => ['info' => 'Campaign', 'content' => 'Email content', 'language' => 'Language', 'audience' => 'Audience', 'schedule' => 'Schedule', 'sending' => 'Sending'],
        'name' => 'Campaign name', 'description' => 'Description (internal)', 'category' => 'Category',
        'category_hint' => 'The subscription people can unsubscribe from. Its consent rule decides who may receive it.',
        'template' => 'Email template', 'no_template' => '— Choose a template —', 'template_hint' => 'Design the email (English and Arabic) in',
        'default_locale' => 'Default language', 'locale_hint' => 'Each person gets their own language when the template has it; otherwise the fallback language (Settings).',
        'recipients' => 'Who receives it', 'plan' => 'Plan', 'bundles' => 'Plans', 'active_within' => 'Active within the last … days', 'inactive_for' => 'Inactive for at least … days',
        'activity_hint' => 'Activity = last sign-in or use of Socialeaz. People with no recorded activity are in neither activity group.',
        'estimate' => 'Count recipients', 'counting' => 'Counting…', 'will_receive' => 'people will receive it',
        'repeat' => 'Repeats', 'time' => 'Time', 'days' => 'Days', 'month_day' => 'Day of the month', 'month_day_hint' => 'A day the month doesn\'t have (e.g. 31 in April) means its last day.',
        'at' => 'Date and time (YYYY-MM-DD HH:MM)', 'every' => 'Every', 'timezone' => 'Timezone', 'send_mode' => 'Send at',
        'starts_at' => 'Start (optional)', 'ends_at' => 'End (optional)', 'dates' => 'Dates',
        'catch_up' => 'Catch-up window (hours)', 'catch_up_hint' => 'If the server was down or the campaign paused, a run is still sent this long after its time. After that it is recorded as missed and never sent late.',
        'next_runs' => 'Next runs', 'sender_name' => 'Sender name', 'sender_email' => 'Sender address', 'default_sender' => 'Default sender',
        'ignore_caps' => 'Ignore the frequency limit', 'ignore_caps_hint' => 'Only for essential announcements. Consent and unsubscribes still apply.',
        'report_period' => 'Report period', 'report_period_hint' => 'The period business figures (posts, engagement, CRM) cover. Each person only ever sees figures from their own accounts.',
        'skip_without_data' => 'Don\'t send when these figures are all empty or 0', 'skip_without_data_hint' => 'For reports: a person with nothing to report is skipped (reason "No data to report") instead of getting an empty email. Leave all unticked to always send.',
        'skips_when' => 'skipped when all of these are empty: :figures',
        'saved_as_draft' => 'New campaigns are saved as drafts: nothing is sent until you activate it.',
    ],

    'schedule' => [
        'types' => ['weekly' => 'Weekly', 'monthly' => 'Monthly', 'once' => 'Once', 'interval' => 'Every N days / weeks'],
        'units' => ['days' => 'days', 'weeks' => 'weeks'],
        'weekly_on' => 'Weekly on :days at :time', 'monthly_on' => 'Monthly on the :day at :time', 'once_at' => 'Once on :at', 'every' => 'Every :n :unit at :time',
        'first_day' => 'first day', 'last_day' => 'last day', 'day_n' => 'day :n',
    ],
    'days' => [0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'],

    'actions' => [
        'open' => 'Open', 'edit' => 'Edit', 'save' => 'Save', 'cancel' => 'Cancel', 'delete' => 'Delete draft', 'duplicate' => 'Duplicate',
        'activate' => 'Activate', 'pause' => 'Pause', 'resume' => 'Resume', 'archive' => 'Archive', 'run_now' => 'Run now', 'dry_run' => 'Dry run',
        'send_test' => 'Send test email',
    ],
    'confirm' => [
        'activate' => 'Activate this campaign? It will send automatically on its schedule.',
        'archive' => 'Archive this campaign? It stops for good and anything not yet sent is cancelled.',
        'delete' => 'Delete this draft permanently?',
        'run_now' => 'Send this campaign now to :n people? This is an extra send in addition to the schedule.',
        'unsuppress' => 'Allow emails to this address again?',
    ],
    'flash' => [
        'created' => 'Campaign saved as a draft.', 'saved' => 'Saved.', 'activated' => 'Campaign activated. Next run: :next.', 'resumed' => 'Campaign resumed. Next run: :next.',
        'paused' => 'Campaign paused. Nothing more is sent until you resume it.', 'archived' => 'Campaign archived.', 'deleted' => 'Deleted.', 'duplicated' => 'Copied as a draft.',
        'run_started' => 'Run started. Emails go out at the configured sending rate.', 'draft_discarded' => 'Draft discarded.',
        'suppressed' => 'Address blocked.', 'unsuppressed' => 'Address removed from the suppression list.',
    ],
    'errors' => [
        'not_active' => 'Only an active campaign can do this.', 'not_editable' => 'This campaign can no longer be changed.',
        'category_inactive' => 'Its category is switched off.', 'no_published_template' => 'Its template has no published version in the default or fallback language.',
        'no_template_content' => 'The template has no content in that language yet.',
        'no_future_run' => 'The schedule has no future run (check the dates and the one-time date).', 'sender_not_allowed' => 'That sender address isn\'t allowed (ENGAGEMENT_ALLOWED_SENDERS).',
        'delete_draft_only' => 'Only a draft that never ran can be deleted. Archive it instead.', 'template_in_use' => 'This template is used by a campaign.',
    ],
    'validation' => [
        'month_day' => 'Choose first, last or a day from 1 to 31.',
        'condition' => 'A "show only if" condition uses an unknown variable or operator.',
        'https_only' => 'Links and images must use https:// (or a variable link). Not allowed: :url',
    ],

    'dry_run' => [
        'title' => 'Dry run', 'intro' => 'A simulation: who would receive this campaign, who is excluded and why, what the subject looks like, and when it runs. Nothing is sent or stored.',
        'simulate_at' => 'Simulate the run of', 'recalculate' => 'Recalculate',
        'at_hint' => 'Leave empty for the next scheduled run. Enter any date (for example a Monday or the 1st of a month) to check it without waiting or changing the schedule.',
        'run_key' => 'Run key', 'recipients' => 'Recipients', 'excluded' => 'Excluded (:n)', 'sample' => 'Sample', 'will_send' => 'Would receive it', 'nobody' => 'Nobody matches this audience.',
        'rendered' => 'Rendered subjects (real recipients, not sent)', 'no_previews' => 'No preview: no eligible recipient or no template content.', 'next_10' => 'Next 10 runs',
        'run_now_body' => 'Sends this campaign now to :n people, in addition to its schedule. The frequency limit, consent and unsubscribes still apply.',
        'would_skip' => 'Would be skipped: no data to report', 'figures' => 'Figures (:period):',
        'send_to' => 'Send now to :n people',
    ],

    'executions' => [
        'intro' => 'Every run, scheduled or manual. Each run is unique per period, so the same email is never sent twice.',
        'run' => 'Run', 'trigger' => 'Started by', 'for' => 'Scheduled for', 'finished' => 'Finished', 'reasons' => 'Why people were skipped',
        'no_deliveries' => 'No recipients.', 'sent_of' => ':sent of :total sent', 'attempts' => 'Attempts: :n',
        'sent_meaning' => 'Sent = accepted by the mail server. Delivery and opens are not reported by the current provider.',
    ],

    'reasons' => [
        'account_inactive' => 'Account suspended', 'invalid_email' => 'Invalid email address', 'unverified' => 'Email not verified', 'suppressed' => 'Bounced, complained or blocked',
        'category_inactive' => 'Category switched off', 'unsubscribed' => 'Unsubscribed from this category', 'no_consent' => 'Has not agreed to this category',
        'frequency_cap_day' => 'Daily email limit reached', 'frequency_cap_week' => 'Weekly email limit reached', 'missed_window' => 'Too late (missed its window)',
        'campaign_archived' => 'Campaign archived', 'account_deleted' => 'Account deleted', 'no_published_template' => 'No published template', 'send_error' => 'Mail server error',
        'no_report_data' => 'No data to report',
        'interrupted' => 'Interrupted (not retried to avoid a duplicate)',
    ],

    'templates' => [
        'intro' => 'Email designs for engagement campaigns, in English and Arabic. Branding, header and footer come from the shared layout (Email templates → Branding).',
        'new' => 'New template', 'name' => 'Template name', 'create' => 'Create', 'empty' => 'No templates yet.', 'not_published' => 'not published',
        'campaigns_count' => '{0} Not used|{1} :n campaign|[2,*] :n campaigns',
        'edit_intro' => 'Content blocks only; the layout is fixed. Publish each language - campaigns use the published version.',
        'discard_draft' => 'Discard draft', 'confirm_discard' => 'Discard your unpublished changes? The published version stays.',
        'business_data' => 'Business data (recipient\'s own accounts)',
        'variables_hint' => 'Click to insert at the cursor. Business figures come from the recipient\'s own accounts only and are empty when there is no data.',
        'cta_hint' => 'Use {{ dashboard_url }} to open Socialeaz in the recipient\'s language. Links must use https://.',
        'footer_note' => 'The unsubscribe and preference links are added to the footer automatically.',
        'show_if' => 'Show this block', 'always' => 'always', 'ops' => ['filled' => 'when it has a value', 'empty' => 'when it is empty or 0', 'gt' => 'when it is greater than', 'eq' => 'when it equals'],
        'formatting' => 'Formatting: **bold**, *italic*, [link text](https://…). Links must start with https:// or be a variable such as {{ dashboard_url }}.',
    ],

    'variables' => [
        'user_name' => 'Recipient\'s full name', 'first_name' => 'Recipient\'s first name', 'user_email' => 'Recipient\'s email',
        'workspace_name' => 'Their first workspace', 'organization_name' => 'Business name (business profile)',
        'subscription_plan' => 'Current plan', 'subscription_status' => 'Plan status', 'subscription_expiry' => 'Plan end date',
        'current_month' => 'Month of the run', 'previous_month' => 'Previous month', 'current_year' => 'Year of the run', 'current_date' => 'Date of the run',
        'application_name' => 'Application name (branding)', 'support_email' => 'Support email (branding)',
        'dashboard_url' => 'Link to their dashboard', 'login_url' => 'Sign-in link', 'preferences_url' => 'Email preference centre (signed)', 'unsubscribe_url' => 'Unsubscribe from this category (signed)',
        'posts_published_last_7_days' => 'Posts published in the last 7 days', 'posts_published_last_month' => 'Posts published last month', 'scheduled_posts_next_7_days' => 'Posts scheduled for the next 7 days',
        'report_period_label' => 'Report period (e.g. November 2026)',
        'posts_published' => 'Posts published', 'scheduled_posts' => 'Posts scheduled', 'total_engagements' => 'Engagements', 'total_views' => 'Views', 'total_reach' => 'Reach',
        'connected_accounts' => 'Connected accounts', 'leads_generated' => 'New leads', 'deals_created' => 'Deals created', 'deals_won' => 'Deals won', 'deals_won_value' => 'Value of deals won',
        'open_deals' => 'Open deals', 'crm_activities_completed' => 'CRM activities completed', 'crm_tasks_due' => 'CRM tasks due in the next 7 days', 'crm_updates' => 'CRM activity (leads + deals + completed activities)',

    ],

    'variable_help' => [
        'report_period_label' => 'The period the report covers, in the recipient\'s language.',
        'posts_published' => 'Posts published in the report period (each platform counts once).',
        'scheduled_posts' => 'Posts waiting to be published after the run.',
        'total_engagements' => 'Likes, comments, shares and saves on the period\'s posts, as reported by the platforms. Empty when no platform reported figures.',
        'total_views' => 'Views of the period\'s posts, as reported by the platforms. Empty when not reported.',
        'total_reach' => 'Reach of the period\'s posts, as reported by the platforms. Empty when not reported.',
        'connected_accounts' => 'Social accounts connected and working.',
        'leads_generated' => 'CRM leads created in the report period.',
        'deals_created' => 'CRM deals created in the report period.',
        'deals_won' => 'CRM deals won in the report period.',
        'deals_won_value' => 'Total value of the deals won, per currency (never converted). Empty when none.',
        'open_deals' => 'CRM deals open at the time of the run.',
        'crm_activities_completed' => 'CRM activities (tasks, calls, meetings…) completed in the period.',
        'crm_tasks_due' => 'Open CRM activities due in the 7 days after the run.',
        'crm_updates' => 'New leads + new deals + completed activities: use it to show or hide a CRM section.',
    ],
    'report_periods' => ['auto' => 'Automatic (monthly schedule: previous month · weekly: previous 7 days · otherwise: previous 30 days)', 'previous_7_days' => 'The 7 days before the run', 'previous_month' => 'The previous calendar month', 'previous_30_days' => 'The 30 days before the run'],
    'registry' => [
        'title' => 'Variable registry', 'intro' => 'Every variable a template may use. Business figures are read from the recipient\'s own accounts only (themselves and the workspaces they own); team members and anyone else get empty values. Nothing is estimated.',
        'variable' => 'Variable', 'description' => 'Description', 'example' => 'Example', 'source' => 'Data source', 'availability' => 'Availability', 'permission' => 'Who sees a value',
        'availabilities' => ['all' => 'Always', 'synced' => 'When the platforms report it', 'crm' => 'From the CRM', 'unavailable' => 'Not available here'],
        'permissions' => ['all' => 'Every recipient', 'recipient' => 'The recipient (signed for them)', 'owner' => 'Account owners - their own accounts only'],
    ],
    'settings' => [
        'send_rate_per_minute' => 'Emails per minute', 'send_rate_per_minute_hint' => 'Keep within your mail provider\'s limits.',
        'batch_size' => 'Batch size', 'batch_size_hint' => 'People read from the database at a time when a run starts.',
        'cap_per_day' => 'Max engagement emails per person per day', 'cap_per_day_hint' => '0 = no limit. Transactional emails never count.',
        'cap_per_week' => 'Max engagement emails per person per week', 'cap_per_week_hint' => '0 = no limit.',
        'catch_up_hours' => 'Default catch-up window (hours)', 'catch_up_hours_hint' => 'Default for new campaigns.',
        'fallback_locale' => 'Fallback language', 'fallback_locale_hint' => 'Used when a template has no version in the person\'s language.',
        'timezone' => 'Default timezone',
        'sending' => 'Sending', 'mailer' => 'Mailer', 'sender' => 'Default sender', 'allowed_senders' => 'Allowed sender addresses', 'allowed_hosts' => 'Allowed link / image hosts',
        'any_https' => 'Any https:// address',
        'env_hint' => 'Set on the server (.env): ENGAGEMENT_MAILER, ENGAGEMENT_FROM_ADDRESS, ENGAGEMENT_FROM_NAME, ENGAGEMENT_ALLOWED_SENDERS, ENGAGEMENT_ALLOWED_URL_HOSTS.',
        'shared_mailer' => 'Engagement emails currently go through the same mailer as transactional emails (:mailer). Set ENGAGEMENT_MAILER to a separate sending subdomain or provider stream before large sends, to protect password-reset and alert deliverability.',
    ],

    'public' => [
        'preferences_title' => 'Email preferences', 'preferences_body' => 'Choose which Socialeaz updates :email receives.',
        'save' => 'Save preferences', 'saved' => 'Your preferences are saved.', 'unsubscribe_all' => 'Unsubscribe from all of these updates',
        'transactional_note' => 'Account and security emails (sign-in, password, billing, post alerts) are not affected.',
        'unsubscribe_title' => 'Unsubscribe', 'unsubscribe_body' => 'Stop receiving ":category" emails from Socialeaz?', 'unsubscribe_confirm' => 'Unsubscribe',
        'unsubscribed_title' => 'You are unsubscribed', 'unsubscribed_body' => 'You won\'t receive ":category" emails anymore.', 'manage_all' => 'Manage all email preferences',
        'link_expired_title' => 'This link isn\'t valid', 'link_expired_body' => 'The link is incomplete or has been changed. Use the link from a recent email.',
    ],
];
