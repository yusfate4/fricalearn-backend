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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
    'key' => env('OPENAI_API_KEY'),
],

 'oak' => [
        'api_url' => env('OAK_API_URL'),
        'api_key' => env('OAK_API_KEY'),
    ],

    // Cloudflare Turnstile (signup CAPTCHA). Keys live in .env only.
    // Leave TURNSTILE_SECRET empty until the new Register page is live.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret'   => env('TURNSTILE_SECRET'),
    ],

    // Key that unlocks the /force-migrate-7788 and /storage-link-7788 tools.
    // Set MAINTENANCE_KEY in .env; when empty, those routes return 404.
    'maintenance' => [
        'key' => env('MAINTENANCE_KEY'),
    ],

];
