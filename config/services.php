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

    // Centrifugo pushes chat changes to browsers (App\Support\Realtime); off until all three are set.
    'centrifugo' => [
        // Where the API publishes, inside the server (e.g. http://centrifugo:8000).
        'url' => env('CENTRIFUGO_URL'),
        'api_key' => env('CENTRIFUGO_API_KEY'),
        // Signs the browsers' connection tokens; Centrifugo checks them with the same secret.
        'secret' => env('CENTRIFUGO_SECRET'),
        // Where browsers connect; empty: APP_URL as ws(s)://…/connection/websocket.
        'ws_url' => env('CENTRIFUGO_WS_URL'),
    ],

    // Sign in with Google (GoogleAuthController); off until the client id and secret are set.
    // The AI command chat (AssistantController): Claude, called from the server only.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/auth/google/callback'),
        // Only people of this Google Workspace domain (e.g. yourcompany.mn) may sign in.
        'allowed_domain' => env('GOOGLE_ALLOWED_DOMAIN'),
        // Whether someone without an account gets one; false lets in only existing users.
        'signup' => (bool) env('GOOGLE_ALLOW_SIGNUP', true),
    ],

];
