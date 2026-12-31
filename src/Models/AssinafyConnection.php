<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Models;

use Assinafy\Laravel\Assinafy;
use Assinafy\Laravel\Exceptions\ReconnectRequiredException;
use Assinafy\Laravel\OAuthFlow;
use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Resources\WebhookResource;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One workspace connected through OAuth for one owner. Tokens and the webhook secret are encrypted.
 *
 * Create it with {@see OAuthFlow::connect()}.
 *
 * @property int $id
 * @property string $owner_type
 * @property int|string $owner_id
 * @property string $account_id
 * @property string $access_token
 * @property string|null $refresh_token
 * @property list<string> $scopes
 * @property Carbon $expires_at
 * @property string|null $webhook_endpoint_id
 * @property string|null $webhook_secret
 */
class AssinafyConnection extends Model
{
    /** Renew this many seconds before the token expires. */
    private const EXPIRY_MARGIN = 60;

    protected $hidden = ['access_token', 'refresh_token', 'webhook_secret'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'scopes' => 'array',
        'expires_at' => 'datetime',
    ];

    /**
     * The user or team the workspace was connected for.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Store the tokens of an approval, replacing those of an earlier one for the same workspace.
     *
     * @internal
     *
     * @param  array<string, mixed>  $tokens  the response of `POST /oauth/token`
     */
    public static function storeFor(Model $owner, string $accountId, #[\SensitiveParameter] array $tokens): self
    {
        $identity = [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'account_id' => $accountId,
        ];

        $connection = self::query()->where($identity)->first();
        if ($connection === null) {
            return (new self())->forceFill($identity)->storeTokens($tokens);
        }

        return $connection->locked(fn () => $connection->storeTokens($tokens));
    }

    /**
     * A client for the connected workspace, renewing the access token first when it is about to expire.
     *
     * Ask for a client per request or job rather than keeping one: its token lasts one hour. Call it
     * outside database transactions, because a rollback would discard the renewed refresh token.
     *
     * ```php
     * $documents = $connection->client()->documents()->list();
     * ```
     *
     * Renewal calls `POST /oauth/token` with `grant_type=refresh_token`, one at a time per connection.
     *
     * @throws ReconnectRequiredException when the token expired and cannot be renewed
     * @throws ApiException when the token endpoint refuses the application
     * @throws NetworkException on a transport failure
     * @throws LockTimeoutException when another renewal does not finish in time
     */
    public function client(): AssinafyClient
    {
        if ($this->expiring()) {
            $this->locked(function (): void {
                $this->refresh();
                if ($this->expiring()) {
                    $this->renew();
                }
            });
        }

        return app(Assinafy::class)->forBearer($this->access_token, $this->account_id);
    }

    /**
     * Deliver this workspace's events to the package's webhook route, signed with their own secret.
     *
     * Creates the endpoint on the first call and updates it afterwards. Owners who connected the same
     * workspace share one endpoint. An endpoint left at this URL by an earlier connection is replaced.
     *
     * Needs the `webhooks:write` scope, and `route('assinafy.webhook')` must be a public HTTPS URL. A
     * workspace holds 1 endpoint, or up to 3 on paid plans.
     *
     * Request, `POST /accounts/{account_id}/webhooks/endpoints`:
     * ```php
     * [
     *     'url' => 'https://app.example.com/assinafy/webhook',
     *     'email' => 'ops@example.com',
     *     'events' => ['document_ready', 'signer_signed_document'],
     *     'name' => 'Example App',
     *     'is_active' => true,
     *     'signing_enabled' => true,
     * ]
     * ```
     *
     * @param  string  $email  the address told about failing deliveries
     * @param  non-empty-list<string>  $events  the events to deliver
     *
     * @throws ApiException `403` without the scope or past the plan's limit; `400` on an
     *                      unknown event
     */
    public function enableWebhooks(string $email, array $events): void
    {
        $webhooks = $this->client()->webhooks();

        $shared = $this->webhook_endpoint_id === null ? $this->sharingWebhook()->first() : null;
        if ($shared !== null) {
            $this->forceFill($shared->only('webhook_endpoint_id', 'webhook_secret'))->save();
        }

        if ($this->webhook_endpoint_id !== null) {
            $webhooks->updateEndpoint($this->webhook_endpoint_id, [
                'email' => $email, 'events' => $events, 'is_active' => true,
            ]);

            return;
        }

        $endpoint = $this->createWebhookEndpoint($webhooks, $email, $events);
        $this->forceFill([
            'webhook_endpoint_id' => $endpoint['id'],
            'webhook_secret' => $endpoint['secret'] ?? $webhooks->rotateEndpointSecret($endpoint['id']),
        ])->save();
    }

    /**
     * Remove the webhook endpoint unless another owner still uses it, revoke the tokens and delete the record.
     *
     * Calls `POST /oauth/revoke`. When the workspace already ended the connection, only the record is
     * left to delete. A transport or server failure keeps the record, so the call can be repeated.
     *
     * @throws ApiException when the token endpoint refuses the application, or on a server failure
     * @throws NetworkException on a transport failure
     */
    public function disconnect(): void
    {
        if ($this->webhook_endpoint_id !== null && $this->sharingWebhook()->doesntExist()) {
            try {
                $this->client()->webhooks()->deleteEndpoint($this->webhook_endpoint_id);
            } catch (ReconnectRequiredException) {
                // The connection already ended, so the endpoint is out of reach.
            } catch (ApiException $e) {
                // Refused because the endpoint, the scope or the connection is already gone.
                if (!in_array($e->getStatusCode(), [401, 403, 404], true)) {
                    throw $e;
                }
            }
        }

        $this->locked(function (): void {
            $this->refresh();
            app(Assinafy::class)->oauth()->revoke($this->refresh_token ?? $this->access_token);
            $this->delete();
        });
    }

    /**
     * Create the endpoint, replacing one whose secret was lost with an earlier connection.
     *
     * @param  non-empty-list<string>  $events
     * @return array<string, mixed>
     */
    private function createWebhookEndpoint(WebhookResource $webhooks, string $email, array $events): array
    {
        $url = route('assinafy.webhook');
        $create = fn (): array => $webhooks->createEndpoint(
            $url,
            $email,
            $events,
            config('app.name'),
            signingEnabled: true,
        );

        try {
            return $create();
        } catch (ApiException $e) {
            // A taken URL answers 400, or 403 when its endpoint also fills the plan's limit.
            $taken = in_array($e->getStatusCode(), [400, 403], true)
                && rescue(fn () => $webhooks->deleteEndpointByUrl($url), report: false) !== null;

            return $taken ? $create() : throw $e;
        }
    }

    /**
     * Other connections to the same workspace that hold its webhook endpoint.
     *
     * @return Builder<self>
     */
    private function sharingWebhook(): Builder
    {
        return self::query()
            ->where('account_id', $this->account_id)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('webhook_endpoint_id');
    }

    private function expiring(): bool
    {
        return $this->expires_at->lte(now()->addSeconds(self::EXPIRY_MARGIN));
    }

    private function renew(): void
    {
        if ($this->refresh_token === null) {
            throw new ReconnectRequiredException('The Assinafy connection expired; the owner must connect again');
        }

        // After a transport failure the token stays stored. If the server had already replaced it the
        // connection is lost either way; if it had not, the next attempt renews it.
        try {
            $tokens = app(Assinafy::class)->oauth()->refresh($this->refresh_token);
        } catch (ApiException $e) {
            if (($e->getResponseData()['error'] ?? null) !== 'invalid_grant') {
                throw $e;
            }
            // Resending a refused refresh token looks like a replay to the server: forget it.
            $this->forceFill(['refresh_token' => null])->save();

            throw new ReconnectRequiredException('The Assinafy connection ended; the owner must connect again', 0, $e);
        }

        // The token endpoint may leave out what did not change.
        $this->storeTokens($tokens + ['refresh_token' => $this->refresh_token, 'scope' => implode(' ', $this->scopes)]);
    }

    /** @param  array<string, mixed>  $tokens */
    private function storeTokens(#[\SensitiveParameter] array $tokens): self
    {
        $this->forceFill([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'scopes' => array_values(array_filter(explode(' ', $tokens['scope'] ?? ''))),
            'expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
        ])->save();

        return $this;
    }

    /**
     * Run a callback while no other process renews, replaces or revokes this connection's tokens.
     *
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function locked(\Closure $callback): mixed
    {
        // Outlives the slowest token request, so the lock is never released while one is in flight.
        $timeout = (int) config('assinafy.timeout');

        return Cache::lock('assinafy:connection:' . $this->getKey(), $timeout + 30)->block($timeout, $callback);
    }
}
