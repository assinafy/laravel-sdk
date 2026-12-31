<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Tests;

use Assinafy\Laravel\Events\WebhookReceived;
use Assinafy\Laravel\Models\AssinafyConnection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

class WebhookTest extends TestCase
{
    private const BODY = '{"id":42,"event":"document_ready","account_id":"account-id","object":{"id":"document-id"},"payload":[]}';

    public function test_a_signed_delivery_is_dispatched_once(): void
    {
        Event::fake([WebhookReceived::class]);

        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();
        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertDispatched(fn (WebhookReceived $event) => $event->webhookId === 'message-1'
            && $event->type === 'document_ready'
            && $event->accountId === 'account-id'
            && $event->event['object']['id'] === 'document-id');
    }

    public function test_unauthentic_deliveries_are_refused(): void
    {
        Event::fake([WebhookReceived::class]);

        $this->deliver(self::BODY, 'another-secret')->assertUnauthorized();
        $this->deliver(self::BODY, 'workspace-secret', time() - 301)->assertUnauthorized();
        $this->postJson('/assinafy/webhook', json_decode(self::BODY, true))->assertUnauthorized();
        config(['assinafy.webhook.secret' => null]);
        $this->deliver(self::BODY, 'workspace-secret')->assertUnauthorized();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_a_signed_body_that_is_not_json_is_refused(): void
    {
        $this->deliver('nope', 'workspace-secret')->assertBadRequest();
    }

    public function test_a_failing_listener_lets_the_next_attempt_through(): void
    {
        $calls = 0;
        Event::listen(function (WebhookReceived $event) use (&$calls) {
            if (++$calls === 1) {
                throw new \RuntimeException('database down');
            }
        });

        $this->deliver(self::BODY, 'workspace-secret')->assertServerError();
        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();
        $this->assertSame(2, $calls);
    }

    public function test_a_connected_workspace_signs_only_for_itself(): void
    {
        Event::fake([WebhookReceived::class]);
        foreach (['tenant-a', 'tenant-b'] as $account) {
            AssinafyConnection::storeFor($this->owner(), $account, $this->tokens())
                ->forceFill(['webhook_secret' => 'whsec_' . base64_encode($account . '-secret')])->save();
        }
        $body = '{"event":"document_ready","account_id":"tenant-a"}';

        $this->deliver($body, 'tenant-b-secret')->assertUnauthorized();
        $this->deliver($body, 'tenant-a-secret')->assertNoContent();

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
    }

    public function test_a_delivery_cannot_be_replayed_under_another_id(): void
    {
        Event::fake([WebhookReceived::class]);
        $timestamp = (string) time();
        $signature = base64_encode(hash_hmac('sha256', "message-1.{$timestamp}." . self::BODY, 'workspace-secret', true));

        $this->call('POST', '/assinafy/webhook', server: [
            'HTTP_HTTP_WEBHOOK_ID' => 'message-1',
            'HTTP_WEBHOOK_ID' => 'message-2',
            'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . $signature,
        ], content: self::BODY)->assertUnauthorized();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_a_workspace_cannot_use_up_the_ids_of_another(): void
    {
        Event::fake([WebhookReceived::class]);
        foreach (['tenant-a', 'tenant-b'] as $account) {
            AssinafyConnection::storeFor($this->owner(), $account, $this->tokens())
                ->forceFill(['webhook_secret' => 'whsec_' . base64_encode($account . '-secret')])->save();
            $this->deliver('{"event":"document_ready","account_id":"' . $account . '"}', $account . '-secret')->assertNoContent();
        }

        Event::assertDispatchedTimes(WebhookReceived::class, 2);
    }

    public function test_a_crashed_request_does_not_lose_the_event(): void
    {
        Event::fake([WebhookReceived::class]);
        // What a request killed while its listeners ran leaves behind.
        cache()->add('assinafy:webhook:account-id:message-1', true, now()->addMinutes(5));

        $this->travel(10)->minutes();
        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();
        $this->travel(7)->days();
        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
    }

    public function test_a_malformed_configured_secret_does_not_stop_connected_workspaces(): void
    {
        config(['assinafy.webhook.secret' => 'malformed']);
        AssinafyConnection::storeFor($this->owner(), 'account-id', $this->tokens())
            ->forceFill(['webhook_secret' => 'whsec_' . base64_encode('tenant-secret')])->save();

        $this->deliver(self::BODY, 'tenant-secret')->assertNoContent();
    }

    public function test_webhooks_work_with_an_api_key_alone(): void
    {
        config(['assinafy.oauth.client_id' => null]);
        Schema::drop('assinafy_connections');

        $this->deliver(self::BODY, 'workspace-secret')->assertNoContent();
        $this->deliver(self::BODY, 'another-secret')->assertUnauthorized();
    }

    /** @return TestResponse<Response> */
    private function deliver(string $body, string $key, ?int $timestamp = null): TestResponse
    {
        $timestamp ??= time();
        $signature = base64_encode(hash_hmac('sha256', "message-1.{$timestamp}.{$body}", $key, true));

        return $this->call('POST', '/assinafy/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => 'message-1',
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . $signature,
        ], content: $body);
    }
}
