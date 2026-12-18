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

    // Puente ActivoPOS (contrato v1): secreto HMAC compartido (openssl rand -hex 32, solo en el .env del VPS) y los
    // business_id de ActivoPOS aceptados, separados por coma (produccion: 33). Sin cualquiera de los dos la API
    // responde 503 no_configurado: nunca queda abierta
    'activopos' => [
        'hmac_secret' => env('ACTIVOPOS_HMAC_SECRET'),
        'business_ids' => env('ACTIVOPOS_BUSINESS_IDS'),
        'ventana_segundos' => 300,
    ],

    // Widget de Android/iOS (cifras del dia y otorgado/cobrado del mes, sin login): exige WIDGET_KPI_PUBLICO=true y
    // ?t= igual a WIDGET_KPI_TOKEN. Si falta cualquiera de los dos, la ruta responde 404.
    'widget_kpi' => [
        'publico' => env('WIDGET_KPI_PUBLICO', false),
        'token' => env('WIDGET_KPI_TOKEN'),
    ],

];
