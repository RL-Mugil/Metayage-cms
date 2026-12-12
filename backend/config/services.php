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

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI'),
    ],

    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
        'model'   => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
    ],

    'expo' => [
        'access_token' => env('EXPO_ACCESS_TOKEN'),
    ],

    // Cloudflare Turnstile — bot check on the login form (AuthController::login()).
    // site_key is public (shared to the frontend via HandleInertiaRequests); secret_key is
    // server-only and must never reach the client. Both blank = Turnstile silently disabled
    // (see AuthController::verifyTurnstile()) rather than locking out login in dev/local envs.
    // Recipient of enquiries from the public marketing-site contact form.
    'contact' => [
        'recipient' => env('CONTACT_RECIPIENT'),
    ],

    // Operational alert emails (errors, failed jobs, Zoho reconcile) go to this one address only. System admins and
    // directors still get the in-app notification but are never emailed automatically.
    // Self-hosted GlitchTip (ops/glitchtip). Blank = do not forward. Format: http://<public-key>@127.0.0.1:8100/<project-id>
    'glitchtip' => [
        'dsn' => env('GLITCHTIP_DSN', ''),
    ],

    'ops_alerts' => [
        'email' => env('OPS_ALERT_EMAIL', 'mugilvannan@myipstrategy.com'),
    ],

    'turnstile' => [
        'site_key'   => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    // Indian GST configuration. Override per-client/per-invoice when needed.
    'gst' => [
        'standard_rate'  => (float) env('GST_STANDARD_RATE', 18),  // % — most IP services
        'export_rate'    => (float) env('GST_EXPORT_RATE',   0),    // % — zero-rated exports
    ],

    // canpatentit.com static site root (written by InsightPublisher).
    'cpi' => [
        'site_path' => env('CPI_SITE_PATH', '/var/www/canpatentit'),
    ],

    // Error monitoring webhook (point at a self-hosted n8n workflow, which
    // can forward to GlitchTip / email / Slack). Empty = monitoring disabled.
    'monitoring' => [
        'webhook' => env('MONITORING_WEBHOOK'),
    ],

];
