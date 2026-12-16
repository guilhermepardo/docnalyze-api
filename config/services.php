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

    'cloudinary' => [
        'url' => env('CLOUDINARY_URL'),
        'folder' => env('CLOUDINARY_FOLDER', 'docnalyze'),
    ],

    'pdfviewer' => [
        'url' => env('PDFVIEWER_URL', 'http://localhost:6001'),
        // Must match the server's DOCUMENT_SLIDING_EXPIRATION_TIME (docker-compose.yml passes it the same variable).
        'document_sliding_expiration_minutes' => (int) env('PDFVIEWER_DOCUMENT_SLIDING_EXPIRATION_TIME', 5),
        // Cache store holding each file's open document (fileId <-> hashId); null is the default store.
        'cache_store' => env('PDFVIEWER_CACHE_STORE'),
    ],

    'word_processor' => [
        'url' => env('WORD_PROCESSOR_URL', 'http://localhost:6002'),
    ],

    'qdrant' => [
        'url' => env('QDRANT_URL', 'http://localhost:6333'),
        // Empty when the server runs without one (docker-compose.yml passes it the same variable).
        'api_key' => env('QDRANT_API_KEY'),
        'timeout' => (int) env('QDRANT_TIMEOUT', 10),
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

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

];
