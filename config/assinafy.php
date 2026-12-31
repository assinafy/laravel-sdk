<?php

declare(strict_types=1);

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Resources\OAuthResource;

return [

    /*
    |--------------------------------------------------------------------------
    | Workspace credentials
    |--------------------------------------------------------------------------
    |
    | The API key and account ID of your own workspace. Leave them empty when
    | the application only acts on workspaces connected through OAuth.
    |
    */

    'api_key' => env('ASSINAFY_API_KEY'),

    'account_id' => env('ASSINAFY_ACCOUNT_ID'),

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    |
    | Timeouts are in seconds. Set a log channel to record request paths,
    | statuses and sizes; credentials and payloads are never logged.
    |
    */

    'base_url' => env('ASSINAFY_BASE_URL', Configuration::DEFAULT_BASE_URL),

    'timeout' => env('ASSINAFY_TIMEOUT', 30),

    'connect_timeout' => env('ASSINAFY_CONNECT_TIMEOUT', 10),

    'log_channel' => env('ASSINAFY_LOG_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Signed deliveries are received at this path and dispatched as the
    | WebhookReceived event. Set the path to null to register no route.
    |
    */

    'webhook' => [
        'path' => env('ASSINAFY_WEBHOOK_PATH', 'assinafy/webhook'),
        'secret' => env('ASSINAFY_WEBHOOK_SECRET'),
        'middleware' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | OAuth application
    |--------------------------------------------------------------------------
    |
    | Lets other people connect their own workspace. The redirect URI must
    | match a registered one exactly. Public applications have no secret.
    |
    */

    'oauth' => [
        'client_id' => env('ASSINAFY_CLIENT_ID'),
        'client_secret' => env('ASSINAFY_CLIENT_SECRET'),
        'redirect_uri' => env('ASSINAFY_REDIRECT_URI'),
        'scopes' => [
            OAuthResource::SCOPE_DOCUMENTS_READ,
            OAuthResource::SCOPE_DOCUMENTS_WRITE,
            OAuthResource::SCOPE_OFFLINE_ACCESS,
        ],
    ],

];
