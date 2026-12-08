<?php

return [

    // Staff accounts must use two-factor sign-in (turned off only in the automated tests).
    'require_staff_2fa' => env('REQUIRE_STAFF_2FA', true),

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


    'frontend_url' => env('FRONTEND_URL', 'http://localhost:4321'),

    // Email + SMS marketing. Leave OMNISEND_API_KEY empty to switch the integration off.
    'omnisend' => [
        'key' => env('OMNISEND_API_KEY'),
        'version' => env('OMNISEND_API_VERSION', '2026-03-15'),
        'base_url' => env('OMNISEND_BASE_URL', 'https://api.omnisend.com/api'),
        'batch' => (int) env('OMNISEND_BATCH', 300), // sends per minute
    ],

    // Cashflows Gateway API (Hosted Payment Page). PAYMENT_GATEWAY=fake skips payment in local dev.
    'payment_gateway' => env('PAYMENT_GATEWAY', 'cashflows'),
    'cashflows' => [
        'configuration_id' => env('CASHFLOWS_CONFIGURATION_ID'),
        'api_key' => env('CASHFLOWS_API_KEY'),
        'live' => env('CASHFLOWS_LIVE', false),
        // Second Cashflows configuration restricted to debit cards (set up by Cashflows). Used for Safe drops and
        // once a player has reached the monthly credit card cap. API key defaults to the main one.
        'debit_configuration_id' => env('CASHFLOWS_DEBIT_CONFIGURATION_ID'),
        'debit_api_key' => env('CASHFLOWS_DEBIT_API_KEY'),
    ],

];
