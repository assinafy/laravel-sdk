<?php

declare(strict_types=1);

use Assinafy\Laravel\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post(config('assinafy.webhook.path'), WebhookController::class)
    ->name('assinafy.webhook')
    ->middleware(config('assinafy.webhook.middleware', []));
