<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // tools/fake-upstream.php
    'exercise_upstream' => [
        'base_url' => env('EXERCISE_UPSTREAM_URL', 'http://127.0.0.1:8099'),
    ],

    'onlyfans' => [
        'base_url' => env('ONLYFANS_BASE_URL', 'https://onlyfans.com'),
        'user_agent' => env('ONLYFANS_USER_AGENT', 'profile-refresh/0.1 (technical exercise; +https://github.com/javierfjimenez/profile-refresh)'),
    ],

    'fansapi' => [
        'base_url' => env('FANSAPI_BASE_URL', 'https://app.fansapi.com'),
        'key' => env('FANSAPI_KEY'),
    ],

];
