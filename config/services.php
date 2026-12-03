<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // The platform's own Cloudflare zone - used by CloudflareDnsService to
    // automate DNS record creation for SendGrid Domain Authentication.
    // Not a per-seller credential: only domains that actually resolve
    // under this one zone get automatic DNS (validated live against
    // Cloudflare's own API, never assumed) - every other seller domain
    // keeps using the existing manual DNS-instructions flow untouched.
    'cloudflare' => [
        'api_token'  => env('CLOUDFLARE_API_TOKEN'),
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'zone_id'    => env('CLOUDFLARE_ZONE_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'payment' => [

        'tamara' => [
            'base_url' => env('TAMARA_BASE_URL'),
            'api_token' => env('TAMARA_API_TOKEN'),
            'notification_token' => env('TAMARA_NOTIFICATION_TOKEN'),
            'payment_type' => env('TAMARA_PAYMENT_TYPE'),
            'instalments' => env('TAMARA_INSTALMENTS', 3),
        ],

	    'tap' => [
		    'base_url' => env('TAP_BASE_URL', 'https://api.tap.company/v2'),
		    'secret_key'  => env('TAP_SECRET_KEY'),
		    'public_key'  => env('TAP_PUBLIC_KEY'),
		    'merchant_id' => env('TAP_MERCHANT_ID'),
	    ],
        'paymob' => [
            'base_url' => env('PAYMOB_BASE_URL', 'https://ksa.paymob.com'),
            'mode' => env('PAYMOB_MODE', 'test'),
            'test' => [
                'public_key' => env('PAYMOB_PUBLIC_KEY'),
                'secret_key' => env('PAYMOB_SECRET_KEY'),
                'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
                'integration_ids' => env('PAYMOB_INTEGRATION_IDS'),
                'api_key' => env('PAYMOB_API_KEY'),
            ],
            'live' => [
                'public_key' => env('PAYMOB_LIVE_PUBLIC_KEY'),
                'secret_key' => env('PAYMOB_LIVE_SECRET_KEY'),
                'hmac_secret' => env('PAYMOB_LIVE_HMAC_SECRET'),
                'integration_ids' => env('PAYMOB_LIVE_INTEGRATION_IDS'),
                'api_key' => env('PAYMOB_LIVE_API_KEY'),
            ],
        ],
        'clickpay' => [
	        'base_url' => env('CLICKPAY_BASE_URL', 'https://secure.clickpay.com.sa'),
	        'secret_key'  => env('CLICKPAY_TOKEN'),
	        'merchant_id' => env('CLICKPAY_PROFILE_ID'),
        ]
    ],
    // No trailing slash - every consumer of this value (OAuth redirect_uri
    // builders across the Messaging and Ads modules) appends a leading-
    // slash path directly, eg. config('services.app_url') . '/...'.
    // A trailing slash here produced a double slash in every callback URL,
    // which would mismatch the redirect_uri registered with each OAuth
    // provider (Meta/X/Zalo/Slack/etc all require an exact match).
    'app_url' => 'https://socialeaz.com',

    /*
    | Localhost X Chat worker (xchat-worker/, X's official Chat XDK) - decrypts
    | encrypted X Chat webhooks and encrypts replies. Never expose it publicly.
    */
    'xchat_worker' => [
        'url'     => env('XCHAT_WORKER_URL', 'http://127.0.0.1:8790'),
        'token'   => env('XCHAT_WORKER_TOKEN'),
        'timeout' => (int) env('XCHAT_WORKER_TIMEOUT', 20),
    ],

    // PageSpeed Insights (Google Suite › Website performance). Optional: without a
    // key Google allows a small shared quota; the admin setting
    // google.pagespeed.api_key takes precedence.
    'google_pagespeed' => [
        'key' => env('GOOGLE_PAGESPEED_API_KEY'),
    ],

    // Microsoft Clarity for the public website (layouts/partials/clarity.blade.php, production only).
    'clarity' => [
        'project_id' => env('CLARITY_PROJECT_ID', 'zlrys9hto4'),
    ],

];
