<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Events;

use Assinafy\SDK\Resources\WebhookResource;

/**
 * A webhook delivery whose signature was verified, dispatched once per `webhook-id`.
 *
 * Event names are the `EVENT_*` constants of {@see WebhookResource}.
 * Deliveries can arrive out of order: fetch the document again before acting on its state.
 */
class WebhookReceived
{
    /**
     * Example `$event`, for `signer_signed_document`:
     * ```php
     * [
     *     'id' => 42,
     *     'event' => 'signer_signed_document',
     *     'message' => null,
     *     'subject' => ['id' => 'signer-id', 'type' => 'Signer', 'name' => 'Example Signer'],
     *     'origin' => ['ip' => '203.0.113.10', 'user-agent' => 'Example/1.0'],
     *     'account_id' => 'account-id',
     *     'created_at' => 1788264000,
     *     'object' => ['id' => 'document-id', 'type' => 'Document', 'name' => 'agreement.pdf'],
     *     'payload' => ['signer_full_name' => 'Example Signer'],
     * ]
     * ```
     *
     * @param  string  $webhookId  the `webhook-id` header, identical on every attempt
     * @param  string|null  $type  the event name, e.g. `document_ready`
     * @param  string|null  $accountId  the workspace the event belongs to
     * @param  array<string, mixed>  $event  the complete decoded delivery
     */
    public function __construct(
        public readonly string $webhookId,
        public readonly ?string $type,
        public readonly ?string $accountId,
        public readonly array $event,
    ) {
    }
}
