<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Http\Controllers;

use Assinafy\Laravel\Events\WebhookReceived;
use Assinafy\Laravel\Models\AssinafyConnection;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Support\WebhookEventParser;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Receives signed deliveries and dispatches {@see WebhookReceived} once for each. */
class WebhookController
{
    /** Shorter than the delay before the API's next attempt, so a crashed request loses nothing. */
    private const PROCESSING_MINUTES = 5;

    /** Longer than the seven days during which the API can deliver an event again. */
    private const DEDUPLICATE_DAYS = 8;

    /**
     * `POST /assinafy/webhook`
     *
     * Request headers: `webhook-id`, `webhook-timestamp` and `webhook-signature`; the body is the
     * JSON shown in {@see WebhookReceived}.
     *
     * Responses: `204` once the listeners ran, or for a repeated delivery; `401` when the signature
     * is missing, wrong or older than five minutes; `400` when the signed body is not JSON. An
     * exception in a synchronous listener answers `500`, and the next attempt runs the listeners again.
     */
    public function __invoke(
        Request $request,
        WebhookEventParser $parser,
        Repository $cache,
        Dispatcher $events,
    ): Response {
        $body = $request->getContent();
        $event = $parser->extractEvent($body);
        $accountId = $parser->getAccountId($event);

        abort_unless($this->authentic($request, $parser, $body, $accountId), 401);
        abort_if($event === null, 400);

        $webhookId = (string) $request->header('webhook-id');
        // Scoped to the workspace, so one cannot use up another's IDs.
        $key = "assinafy:webhook:{$accountId}:{$webhookId}";

        if ($cache->add($key, true, now()->addMinutes(self::PROCESSING_MINUTES))) {
            try {
                $events->dispatch(new WebhookReceived($webhookId, $parser->getEventType($event), $accountId, $event));
            } catch (\Throwable $e) {
                $cache->forget($key);

                throw $e;
            }
            $cache->put($key, true, now()->addDays(self::DEDUPLICATE_DAYS));
        }

        return response()->noContent();
    }

    private function authentic(Request $request, WebhookEventParser $parser, string $body, ?string $accountId): bool
    {
        // Only the headers read afterwards: the parser also accepts aliases such as `Http-Webhook-Id`.
        $headers = [];
        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $name) {
            $headers[$name] = $request->header($name);
        }

        foreach ($this->secrets($accountId) as $secret) {
            try {
                if ($parser->verifySignature($body, $headers, $secret)) {
                    return true;
                }
            } catch (ValidationException $e) {
                // A malformed secret must not stop the deliveries signed with the others.
                report($e);
            }
        }

        return false;
    }

    /**
     * The configured secret, then those of the connections to the workspace the body names. A body
     * naming another workspace only selects a secret its sender does not have.
     *
     * @return iterable<string>
     */
    private function secrets(?string $accountId): iterable
    {
        if (filled($secret = config('assinafy.webhook.secret'))) {
            yield $secret;
        }

        if ($accountId !== null && filled(config('assinafy.oauth.client_id'))) {
            $connections = AssinafyConnection::query()
                ->where('account_id', $accountId)
                ->whereNotNull('webhook_secret')
                ->get();
            foreach ($connections as $connection) {
                yield (string) $connection->webhook_secret;
            }
        }
    }
}
