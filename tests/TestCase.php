<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Tests;

use Assinafy\Laravel\AssinafyServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    use RefreshDatabase;

    protected const API = 'https://api.assinafy.com.br/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [AssinafyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.url' => 'https://app.example.com',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'assinafy.api_key' => 'test-key',
            'assinafy.account_id' => 'account-id',
            'assinafy.webhook.secret' => 'whsec_' . base64_encode('workspace-secret'),
            'assinafy.oauth.client_id' => 'client-id',
            'assinafy.oauth.client_secret' => 'client-secret',
            'assinafy.oauth.redirect_uri' => 'https://app.example.com/assinafy/callback',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        Schema::create('users', fn ($table) => $table->id());
    }

    protected function owner(): User
    {
        $user = new User();
        $user->timestamps = false;
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function tokens(array $overrides = []): array
    {
        return $overrides + [
            'access_token' => 'access-1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'scope' => 'documents:read documents:write',
            'refresh_token' => 'refresh-1',
        ];
    }
}
