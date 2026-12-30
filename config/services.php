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

    'powersales' => [
        'base_url' => env('PS_BASE_URL'),
        'token'    => env('PS_TOKEN'),
        // Paso 0: POWERSALES_SYNC=false en el .env de QA apaga los envíos (post/postBatch) para probar
        // sin mandar nada. Sin la línea queda encendido, así producción no cambia.
        'sync_enabled'      => env('POWERSALES_SYNC', true),
        // BranchId consolidado para clientes (POST /customers) con saldo acumulado de todas las sucursales.
        'cliente_branch_id' => (int) env('PS_CLIENTE_BRANCH_ID', 99),
    ],

    'saldos_watcher' => [
        // true = modo simulación (no mueve cursores ni envía POST a PowerSales)
        'dry_run' => env('SALDOS_WATCHER_DRY_RUN', false),
    ],

];
