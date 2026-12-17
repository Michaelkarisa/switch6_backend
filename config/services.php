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

    'facebook' => [
        'app_id'        => env('FACEBOOK_APP_ID'),
        'app_secret'    => env('FACEBOOK_APP_SECRET'),
        'redirect_uri'  => env('FACEBOOK_REDIRECT_URI'), // https://your-api/v1/facebook/callback
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v21.0'), // pin and test against a real Page before upgrading
        'frontend_url'  => env('FACEBOOK_FRONTEND_RETURN_URL', env('APP_URL')), // where to send the browser after connecting
        'scopes'        => 'pages_show_list,pages_read_engagement',
    ],

    'mpesa' => [
        // Set MPESA_ENABLED=false (or leave credentials blank) to run in
        // simulate mode: STK requests are logged but not actually sent,
        // useful for local/dev environments without Daraja sandbox access.
        'enabled' => env('MPESA_ENABLED', false),
        'env' => env('MPESA_ENV', 'sandbox'), // sandbox | production
        'consumer_key' => env('MPESA_CONSUMER_KEY'),
        'consumer_secret' => env('MPESA_CONSUMER_SECRET'),
        'shortcode' => env('MPESA_SHORTCODE'),
        'passkey' => env('MPESA_PASSKEY'),
        'callback_url' => env('MPESA_CALLBACK_URL'),
        // Receipt look-up (Transaction Status API), used to verify a customer's M-Pesa reference before confirming a
        // payment by hand. Without an initiator + credential the check says "can't confirm" and the admin checks the statement.
        'initiator' => env('MPESA_INITIATOR'),                              // API operator username
        'security_credential' => env('MPESA_SECURITY_CREDENTIAL'),          // the initiator password, encrypted with Safaricom's certificate, base64
        'initiator_password' => env('MPESA_INITIATOR_PASSWORD'),            // alternative: plain password + MPESA_CERT_PATH and we encrypt it
        'cert_path' => env('MPESA_CERT_PATH'),
        'verification_result_url' => env('MPESA_VERIFICATION_RESULT_URL'),  // https://your-api/v1/payments/mpesa/verification/result
        'verification_timeout_url' => env('MPESA_VERIFICATION_TIMEOUT_URL'),// https://your-api/v1/payments/mpesa/verification/timeout
        'sandbox_base_url' => 'https://sandbox.safaricom.co.ke',
        'production_base_url' => 'https://api.safaricom.co.ke',
    ],

    // Shared secret the Rust media server sends as X-Media-Key when it posts a match's HLS replay URL.
    'media_server' => [
        'key' => env('MEDIA_SERVER_KEY'),
    ],

];
