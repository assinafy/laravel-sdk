# Assinafy Laravel SDK

*[Leia em português](README.md) · English*

Laravel package for [Assinafy](https://www.assinafy.com.br) electronic signatures. It uses the
[Assinafy v1 API](https://api.assinafy.com.br/v1/docs) and is built on
[`assinafy/php-sdk`](https://github.com/assinafy/php-sdk). It adds a configured client and facade,
`Http::fake()` support, uploads from requests and storage disks, a webhook route that verifies
signatures, and OAuth connections with encrypted, self-renewing tokens.

Supports PHP 8.3–8.6 with Laravel 12 and 13. Neither has an LTS edition; use the latest of each for new projects.

| Document | Contents |
| --- | --- |
| [docs/REFERENCE.md](docs/REFERENCE.md) | Every class, method, setting and payload of this package |
| [PHP SDK reference](https://github.com/assinafy/php-sdk/blob/main/docs/API_REFERENCE.md) | Every API method with its request and response |

## Installation

```bash
composer require assinafy/laravel-sdk
```

Choose how to authenticate. An application can use one or both:

| | API key | OAuth 2 |
| --- | --- | --- |
| Acts on | Your own workspace | Workspaces your customers connect |
| Client | `Assinafy::documents()` | `$connection->client()->documents()` |
| Setup | The two variables below | [Connect your customers' workspaces](#oauth-connect-your-customers-workspaces) |

```dotenv
ASSINAFY_API_KEY=
ASSINAFY_ACCOUNT_ID=
```

Create the API key in the Assinafy app. Document methods are the same with both. To change other settings, publish the configuration:

```bash
php artisan vendor:publish --tag=assinafy-config
```

## Complete document flow

The flow is: upload → preparation → signer → estimate → assignment → signing → certification → download.

```php
use Assinafy\Laravel\Facades\Assinafy;
use Assinafy\SDK\Resources\AssignmentResource;

// 1. Upload the file from the request and wait for its pages.
$request->validate(['contract' => 'required|file|mimes:pdf,doc,docx,odt|max:25600']);

$document = Assinafy::withFile(
    $request->file('contract'),
    fn (string $path) => Assinafy::documents()->upload($path),
);
Assinafy::documents()->waitUntilReady($document['id']);

// 2. Reuse or create the signer.
$signer = Assinafy::signers()->findByEmail($email)
    ?? Assinafy::signers()->create('Example Signer', $email);

// 3. Estimate before sending.
$signers = [[
    'id' => $signer['id'],
    'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
    'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
    'step' => 1,
]];
$estimate = Assinafy::assignments()->estimateCost($document['id'], $signers);
abort_unless($estimate['has_sufficient_resources'], 402, $estimate['message'] ?? 'Insufficient balance');

// 4. Request the signatures, spending no more than the estimate.
$assignment = Assinafy::assignments()->create($document['id'], $signers, options: [
    'message' => 'Please review and sign.',
    'expires_at' => now()->addDays(30)->toIso8601String(),
    'max_total_credits' => $estimate['total_credits'],
]);
```

The signer receives the link and signs. When the `document_ready` [webhook](#webhooks) arrives,
store the signed file:

```php
use Assinafy\SDK\Resources\DocumentResource;

$document = Assinafy::documents()->get($documentId);

if ($document['status'] === 'certificated') {
    Storage::put(
        "contracts/{$documentId}.pdf",
        Assinafy::documents()->download($documentId, DocumentResource::ARTIFACT_CERTIFICATED),
    );
}
```

`waitUntilReady()` blocks for up to a minute: run the flow in a queued job. Save each ID as soon as it
is created, so a retried job continues from there. `withFile()` also reads from a disk:

```php
Assinafy::withFile('contracts/lease.pdf', fn (string $path) => Assinafy::documents()->upload($path), disk: 's3');
```

You can inject the client instead of using the facade:

```php
use Assinafy\SDK\AssinafyClient;

public function __construct(private readonly AssinafyClient $assinafy) {}
```

## Signature and notification methods

Each signer has one verification method and one notification method. Leave one out and it is
inferred from the other; leave both out for email.

| `verification_method` | `notification_methods` | Requirements |
| --- | --- | --- |
| `Email` | `Email` | An email address |
| `Whatsapp` | `Whatsapp` | A phone number and an eligible plan |
| `DigitalCertificate` | `Email` or `Whatsapp` | ICP-Brasil certificate, CPF or CNPJ in `government_id`, `virtual` method, alone in its step |
| `IdDocumentFaceMatchBasic` | `Email` or `Whatsapp` | Identity document and face check, CPF in `government_id` |

Prices depend on the plan: `estimateCost()` returns the exact total. To remind a signer:

```php
$cost = Assinafy::assignments()->estimateResendCost($documentId, $assignmentId, $signerId);
Assinafy::assignments()->resend($documentId, $assignmentId, $signerId);
$history = Assinafy::assignments()->notificationHistory($documentId);
```

Approvers, signing order, placed fields, envelopes, templates, scheduled sends and embedded signing
work through the same facade. See the
[signer delivery guide](https://github.com/assinafy/php-sdk/blob/main/docs/SIGNER_DELIVERY.md).

## Webhooks

The package receives signed deliveries at `POST /assinafy/webhook`, outside the `web` group, so no
CSRF exception is needed. Create the endpoint once, for example in `php artisan tinker`:

```php
$endpoint = Assinafy::webhooks()->createEndpoint(
    url: route('assinafy.webhook'),
    email: 'ops@example.com',
    events: ['document_ready', 'signer_signed_document', 'signer_rejected_document'],
    name: config('app.name'),
    signingEnabled: true,
);
$endpoint['secret']; // put it in ASSINAFY_WEBHOOK_SECRET
```

Then listen for the event:

```php
use Assinafy\Laravel\Events\WebhookReceived;
use Assinafy\SDK\Resources\WebhookResource;
use Illuminate\Contracts\Queue\ShouldQueue;

class StoreSignedContract implements ShouldQueue
{
    public function handle(WebhookReceived $webhook): void
    {
        if ($webhook->type !== WebhookResource::EVENT_DOCUMENT_READY) {
            return;
        }

        $documentId = $webhook->event['object']['id'];
        // Fetch the document again and store the signed file.
    }
}
```

An invalid signature answers `401`. Each `webhook-id` is dispatched once; use a cache shared by all
servers. Deliveries can arrive out of order, so read the current state from the API.

## OAuth: connect your customers' workspaces

Use OAuth when other people connect their own workspace to your application. For your own workspace,
the API key is enough. Register the application in the Assinafy app and set:

```dotenv
ASSINAFY_CLIENT_ID=
ASSINAFY_CLIENT_SECRET=
ASSINAFY_REDIRECT_URI=https://app.example.com/assinafy/callback
```

```bash
php artisan vendor:publish --tag=assinafy-migrations
php artisan migrate
```

Add two routes. The redirect URI must match the registered one exactly:

```php
use Assinafy\Laravel\OAuthFlow;
use Assinafy\SDK\Exceptions\AssinafyException;

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/assinafy/connect', fn (Request $request, OAuthFlow $oauth) => $oauth->redirect($request->user()));

    Route::get('/assinafy/callback', function (Request $request, OAuthFlow $oauth) {
        try {
            $oauth->connect($request, $request->user());
        } catch (AssinafyException $e) {
            report($e);

            return redirect('/settings')->with('error', 'The workspace was not connected.');
        }

        return redirect('/settings');
    });
});
```

Then act on the connected workspace:

```php
use Assinafy\Laravel\Exceptions\ReconnectRequiredException;
use Assinafy\Laravel\Models\AssinafyConnection;

$connection = AssinafyConnection::whereMorphedTo('owner', $request->user())->firstOrFail();

try {
    $documents = $connection->client()->documents()->list();
} catch (ReconnectRequiredException) {
    return redirect('/assinafy/connect');
}
```

- `client()` renews the token when needed, one process at a time. Ask for it per request or job, and
  outside database transactions: a rollback would lose the renewed refresh token.
- A `401` from the API means the customer revoked the application: ask them to connect again.
- `$connection->enableWebhooks('ops@example.com', ['document_ready'])` delivers the workspace's events
  to the same route, signed with its own secret. It needs the `webhooks:write` scope.
- `$connection->disconnect()` removes the webhook endpoint, revokes the tokens and deletes the record.

One connection covers one workspace. Default scopes are `documents:read`, `documents:write` and
`offline_access`; pass others to `redirect($user, [...])` or change them in the configuration.

## Errors

| Exception | When |
| --- | --- |
| `Assinafy\SDK\Exceptions\ValidationException` | Input refused before the request, or an invalid OAuth callback |
| `Assinafy\SDK\Exceptions\ApiException` | The API refused: see `getStatusCode()` and `getErrorCode()` |
| `Assinafy\SDK\Exceptions\NetworkException` | Timeout or connection failure |
| `Assinafy\Laravel\Exceptions\ReconnectRequiredException` | The OAuth connection can no longer be renewed |

All extend `AssinafyException`. In a job, wait as long as the API asks:

```php
try {
    Assinafy::assignments()->create($documentId, $signers, options: $options, idempotencyKey: $key);
} catch (ApiException $e) {
    if (! $e->isRateLimited()) {
        throw $e;
    }
    $this->release($e->getRetryAfter() ?? 60);
}
```

After a timeout, repeat a creation with the same `idempotencyKey` and nothing is created twice.

## Testing your application

Requests go through Laravel's HTTP fakes:

```php
Http::preventStrayRequests();
Http::fake([
    'api.assinafy.com.br/v1/documents/*' => Http::response([
        'status' => 200, 'message' => '', 'data' => ['id' => 'document-id', 'status' => 'certificated'],
    ]),
]);

$this->assertSame('certificated', Assinafy::documents()->get('document-id')['status']);
Http::assertSent(fn ($request) => $request->hasHeader('X-Api-Key'));
```

## Contributing

```bash
composer install
composer fix     # Pint + PHPCBF
composer check   # validation, Pint, PHPCS (PSR-12), static analysis, tests and dependency audit
```

Tests make no network requests. See the [changelog](CHANGELOG.md). License [MIT](LICENSE).
