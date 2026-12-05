<?php

return [

    'social' => [
        'google_client_id' => env('GOOGLE_CLIENT_ID'),
        'facebook_app_id' => env('FACEBOOK_APP_ID'),
        'facebook_app_secret' => env('FACEBOOK_APP_SECRET'),
        'facebook_client_token' => env('FACEBOOK_CLIENT_TOKEN'),
        'telegram_bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'telegram_bot_username' => env('TELEGRAM_BOT_USERNAME'),
    ],

    'fcm' => [
        'enabled' => env('FCM_ENABLED', false),
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials_path' => env('FCM_SERVICE_ACCOUNT_PATH', env('GOOGLE_APPLICATION_CREDENTIALS')),
    ],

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

    // Value-added-services upstreams. The admin chooses which one receives
    // purchases (Settings → VAS); only providers whose keys are present can be
    // selected. See docs/vas-providers.md.
    'vtpass' => [
        'base_url' => env('VTPASS_BASE_URL', 'https://sandbox.vtpass.com'),
        'api_key' => env('VTPASS_API_KEY'),
        'public_key' => env('VTPASS_PUBLIC_KEY'),
        'secret_key' => env('VTPASS_SECRET_KEY'),
        'webhook_secret' => env('VTPASS_WEBHOOK_SECRET'),
        'timeout' => (int) env('VTPASS_TIMEOUT', 20),
    ],

    // VTU.ng Partner API — https://developer.vtu.ng/docs. Keys are environment
    // locked: a vtu_sk_test_… key only works against the sandbox host.
    'vtu_ng' => [
        'base_url' => env('VTU_NG_BASE_URL', 'https://sandbox.vtu.ng/v1'),
        'api_key' => env('VTU_NG_API_KEY'),
        'webhook_secret' => env('VTU_NG_WEBHOOK_SECRET'),
        'timeout' => (int) env('VTU_NG_TIMEOUT', 20),
        // VTU.ng names the plan/package identifier field per product. Override
        // this one value if the account's reference uses another name.
        'plan_field' => env('VTU_NG_PLAN_FIELD', 'variation_code'),
    ],

];
