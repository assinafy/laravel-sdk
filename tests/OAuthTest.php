<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Tests;

use Assinafy\Laravel\Exceptions\ReconnectRequiredException;
use Assinafy\Laravel\Facades\Assinafy;
use Assinafy\Laravel\Models\AssinafyConnection;
use Assinafy\Laravel\OAuthFlow;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Exceptions\ValidationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\TestWith;

class OAuthTest extends TestCase
{
    private const ISSUER = 'https://auth.assinafy.com.br';

    protected function defineWebRoutes($router): void
    {
        Route::get('/assinafy/connect', fn (OAuthFlow $flow) => $flow->redirect(request()->user()));
        Route::get('/assinafy/callback', fn (OAuthFlow $flow) => [
            'id' => $flow->connect(request(), request()->user())->getKey(),
        ]);
    }

    public function test_a_user_connects_a_workspace(): void
    {
        $this->fakeTokenEndpoint();
        $user = $this->owner();

        $query = $this->start($user);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('documents:read documents:write offline_access', $query['scope']);
        $this->assertSame('https://api.assinafy.com.br', $query['resource']);

        $callback = '/assinafy/callback?' . http_build_query(['code' => 'the-code', 'state' => $query['state'], 'iss' => self::ISSUER]);
        $this->actingAs($user)->get($callback)->assertOk();

        $connection = AssinafyConnection::sole();
        $this->assertTrue($connection->owner->is($user));
        $this->assertSame(['tenant-id', 'access-1', 'refresh-1', ['documents:read', 'documents:write']], [
            $connection->account_id, $connection->access_token, $connection->refresh_token, $connection->scopes,
        ]);
        $this->assertStringNotContainsString('access-1', DB::table('assinafy_connections')->value('access_token'));
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());

        Http::assertSent(fn (Request $request) => $request->url() === self::API . 'oauth/token'
            && $request['grant_type'] === 'authorization_code'
            && $request['client_secret'] === 'client-secret'
            && $query['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '='));

        // The transaction was consumed: the same callback cannot be replayed.
        $this->withoutExceptionHandling()->expectException(ValidationException::class);
        $this->get($callback);
    }

    public function test_a_forged_state_or_issuer_is_refused_before_the_exchange(): void
    {
        $this->withoutExceptionHandling();
        $user = $this->owner();

        foreach ([['state' => 'forged'], ['iss' => 'https://evil.example.com']] as $forgery) {
            $query = $forgery + ['code' => 'the-code', 'state' => $this->start($user)['state'], 'iss' => self::ISSUER];
            try {
                $this->actingAs($user)->get('/assinafy/callback?' . http_build_query($query));
                $this->fail('No exception');
            } catch (ValidationException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_an_approval_cannot_be_completed_for_another_owner(): void
    {
        $state = $this->start($this->owner())['state'];

        try {
            $this->withoutExceptionHandling()->actingAs($this->owner())->get('/assinafy/callback?' . http_build_query([
                'code' => 'the-code', 'state' => $state, 'iss' => self::ISSUER,
            ]));
            $this->fail('No exception');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_declined_approval_is_reported(): void
    {
        $this->withoutExceptionHandling()->expectException(ApiException::class);
        $this->expectExceptionMessage('access_denied');
        $state = $this->start($user = $this->owner())['state'];

        $this->actingAs($user)->get('/assinafy/callback?' . http_build_query([
            'error' => 'access_denied', 'state' => $state, 'iss' => self::ISSUER,
        ]));
    }

    public function test_reconnecting_replaces_the_tokens_and_keeps_the_webhook(): void
    {
        $user = $this->owner();
        AssinafyConnection::storeFor($user, 'tenant-id', $this->tokens())->forceFill(['webhook_secret' => 'whsec_a'])->save();
        AssinafyConnection::storeFor($user, 'tenant-id', $this->tokens(['access_token' => 'access-2']));

        $connection = AssinafyConnection::sole();
        $this->assertSame(['access-2', 'whsec_a'], [$connection->access_token, $connection->webhook_secret]);
    }

    public function test_a_valid_token_is_not_renewed(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'document-id']])]);
        $this->connection()->client()->documents()->get('document-id');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer access-1'));
    }

    public function test_oauth_works_without_an_api_key(): void
    {
        config(['assinafy.api_key' => null, 'assinafy.account_id' => null]);
        $this->fakeTokenEndpoint(['access_token' => 'access-2']);

        $config = $this->connection(['expires_in' => 0])->client()->getConfig();
        $this->assertSame(['access-2', 'tenant-id', ''], [$config->getAccessToken(), $config->getAccountId(), $config->getApiKey()]);

        $this->expectException(\InvalidArgumentException::class);
        Assinafy::documents();
    }

    public function test_an_expiring_token_is_renewed_once_across_instances(): void
    {
        $this->fakeTokenEndpoint(['access_token' => 'access-2', 'refresh_token' => 'refresh-2']);
        $first = $this->connection(['expires_in' => 30]);
        $stale = AssinafyConnection::sole();

        $this->assertSame('access-2', $first->client()->getConfig()->getAccessToken());
        $this->assertSame('access-2', $stale->client()->getConfig()->getAccessToken());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh-1');
        $this->assertSame('refresh-2', AssinafyConnection::sole()->refresh_token);
    }

    public function test_a_renewal_waits_for_the_one_in_progress(): void
    {
        config(['assinafy.timeout' => 1]);
        $connection = $this->connection(['expires_in' => 0]);
        Cache::lock('assinafy:connection:' . $connection->getKey(), 60)->get();

        $this->expectException(LockTimeoutException::class);
        $connection->client(); // A request would fail the test as a stray one.
    }

    public function test_a_renewal_keeps_what_the_response_leaves_out(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'access-2', 'expires_in' => 3600])]);
        $this->connection(['expires_in' => 0])->client();

        $connection = AssinafyConnection::sole();
        $this->assertSame(['refresh-1', ['documents:read', 'documents:write']], [$connection->refresh_token, $connection->scopes]);
    }

    public function test_a_refused_refresh_token_is_never_sent_again(): void
    {
        Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Used'], 400)]);
        $connection = $this->connection(['expires_in' => 0]);

        foreach ([1, 2] as $_) {
            try {
                $connection->client();
                $this->fail('No exception');
            } catch (ReconnectRequiredException) {
            }
        }

        Http::assertSentCount(1);
    }

    public function test_a_transport_failure_keeps_the_stored_tokens(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $connection = $this->connection(['expires_in' => 0]);

        try {
            $connection->client();
            $this->fail('No exception');
        } catch (NetworkException) {
        }

        $this->assertSame('refresh-1', AssinafyConnection::sole()->refresh_token);
    }

    public function test_webhooks_are_enabled_with_a_secret_per_connection(): void
    {
        Http::fake([self::API . 'accounts/tenant-id/webhooks/endpoints*' => Http::response(['status' => 200, 'data' => [
            'id' => 'endpoint-id', 'secret' => 'whsec_c2VjcmV0',
        ]])]);
        URL::forceRootUrl('https://app.example.com');
        URL::forceScheme('https');
        $connection = $this->connection();

        $connection->enableWebhooks('ops@example.com', ['document_ready']);
        $connection->enableWebhooks('ops@example.com', ['document_ready', 'document_expired']);

        $this->assertSame('whsec_c2VjcmV0', AssinafyConnection::sole()->webhook_secret);
        [[$create], [$update]] = Http::recorded()->all();
        $this->assertSame(['https://app.example.com/assinafy/webhook', true], [$create['url'], $create['signing_enabled']]);
        $this->assertSame(['PUT', ['document_ready', 'document_expired']], [$update->method(), $update['events']]);
    }

    public function test_owners_of_one_workspace_share_its_endpoint_until_the_last_disconnects(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'endpoint-id', 'secret' => 'whsec_c2VjcmV0']])]);
        URL::forceRootUrl('https://app.example.com');
        URL::forceScheme('https');
        [$first, $second] = [$this->connection(), $this->connection()];

        $first->enableWebhooks('ops@example.com', ['document_ready']);
        $second->enableWebhooks('ops@example.com', ['document_ready']);
        $this->assertSame('whsec_c2VjcmV0', $second->refresh()->webhook_secret);

        $deletions = fn () => Http::recorded(fn (Request $request) => $request->method() === 'DELETE')->count();
        $first->disconnect();
        $this->assertSame(0, $deletions());
        $second->disconnect();
        $this->assertSame(1, $deletions());
    }

    #[TestWith([400])]
    #[TestWith([403])]
    public function test_an_endpoint_left_by_an_earlier_connection_is_replaced(int $status): void
    {
        URL::forceRootUrl('https://app.example.com');
        URL::forceScheme('https');
        Http::fakeSequence()
            ->push(['status' => $status, 'message' => 'Refused'], $status)
            ->push(['status' => 200, 'data' => []])
            ->push(['status' => 200, 'data' => ['id' => 'endpoint-2', 'secret' => 'whsec_bmV3']]);

        $this->connection()->enableWebhooks('ops@example.com', ['document_ready']);

        $this->assertSame('endpoint-2', AssinafyConnection::sole()->webhook_endpoint_id);
        $this->assertSame(['POST', 'DELETE', 'POST'], Http::recorded()->map(fn (array $pair) => $pair[0]->method())->all());
    }

    public function test_a_plan_refusal_without_a_leftover_endpoint_is_reported(): void
    {
        URL::forceRootUrl('https://app.example.com');
        URL::forceScheme('https');
        Http::fakeSequence()
            ->push(['status' => 403, 'code' => 'PlanRestricted', 'message' => 'Limit'], 403)
            ->push(['status' => 404, 'message' => 'Not found'], 404);

        try {
            $this->connection()->enableWebhooks('ops@example.com', ['document_ready']);
            $this->fail('No exception');
        } catch (ApiException $e) {
            $this->assertSame('PlanRestricted', $e->getErrorCode());
        }
    }

    public function test_disconnecting_revokes_and_deletes(): void
    {
        Http::fake([
            self::API . 'accounts/*' => Http::response(['status' => 401, 'message' => 'Unauthorized'], 401),
            self::API . 'oauth/revoke' => Http::response(['status' => 200, 'data' => []]),
        ]);
        $this->connection()->forceFill(['webhook_endpoint_id' => 'endpoint-id'])->disconnect();

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
        Http::assertSent(fn (Request $request) => $request->url() === self::API . 'oauth/revoke' && $request['token'] === 'refresh-1');
        $this->assertSame(0, AssinafyConnection::count());
    }

    public function test_a_server_failure_keeps_the_connection_so_disconnecting_can_be_repeated(): void
    {
        Http::fake(['*' => Http::response(['status' => 500, 'message' => 'Oops'], 500)]);

        try {
            $this->connection()->forceFill(['webhook_endpoint_id' => 'endpoint-id'])->disconnect();
            $this->fail('No exception');
        } catch (ApiException) {
        }

        $this->assertSame(1, AssinafyConnection::count());
        Http::assertSentCount(1);
    }

    public function test_discovery_uses_the_faked_transport(): void
    {
        Http::fake([self::ISSUER . '/.well-known/oauth-authorization-server' => Http::response(['issuer' => self::ISSUER])]);

        $this->assertSame(self::ISSUER, Assinafy::oauth()->authorizationServerMetadata(self::ISSUER)['issuer']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function connection(array $overrides = []): AssinafyConnection
    {
        return AssinafyConnection::storeFor($this->owner(), 'tenant-id', $this->tokens($overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    private function fakeTokenEndpoint(array $overrides = []): void
    {
        Http::fake([
            self::API . 'oauth/token' => Http::response($this->tokens($overrides)),
            self::API . 'accounts' => Http::response(['status' => 200, 'data' => [['id' => 'tenant-id']]]),
        ]);
    }

    /** @return array<string, string> */
    private function start(User $user): array
    {
        $location = $this->actingAs($user)->get('/assinafy/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::ISSUER . '/oauth/authorize?', (string) $location);
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

        return $query;
    }
}
