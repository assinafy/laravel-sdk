# Reference

Everything this package adds to [`assinafy/php-sdk`](https://github.com/assinafy/php-sdk). The
[SDK reference](https://github.com/assinafy/php-sdk/blob/main/docs/API_REFERENCE.md) documents the
API methods themselves; all of them are reachable from the clients below.

- [Configuration](#configuration)
- [`Assinafy`](#assinafy)
- [API resources](#api-resources)
- [Webhook route](#webhook-route)
- [`OAuthFlow`](#oauthflow)
- [`AssinafyConnection`](#assinafyconnection)
- [Exceptions](#exceptions)

## Configuration

`config/assinafy.php`, published with `php artisan vendor:publish --tag=assinafy-config`.

| Key | Environment variable | Default |
| --- | --- | --- |
| `api_key` | `ASSINAFY_API_KEY` | none |
| `account_id` | `ASSINAFY_ACCOUNT_ID` | none |
| `base_url` | `ASSINAFY_BASE_URL` | `https://api.assinafy.com.br/v1` |
| `timeout` | `ASSINAFY_TIMEOUT` | `30` seconds |
| `connect_timeout` | `ASSINAFY_CONNECT_TIMEOUT` | `10` seconds |
| `log_channel` | `ASSINAFY_LOG_CHANNEL` | none: nothing is logged |
| `webhook.path` | `ASSINAFY_WEBHOOK_PATH` | `assinafy/webhook`; `null` registers no route |
| `webhook.secret` | `ASSINAFY_WEBHOOK_SECRET` | none |
| `webhook.middleware` | | `[]` |
| `oauth.client_id` | `ASSINAFY_CLIENT_ID` | none |
| `oauth.client_secret` | `ASSINAFY_CLIENT_SECRET` | none; public applications have no secret |
| `oauth.redirect_uri` | `ASSINAFY_REDIRECT_URI` | none |
| `oauth.scopes` | | `documents:read`, `documents:write`, `offline_access` |

The log channel receives request paths, statuses and sizes at `debug`, and failures at `error`.
Credentials and payloads are never logged.

## `Assinafy`

Singleton `Assinafy\Laravel\Assinafy`, also behind the facade `Assinafy\Laravel\Facades\Assinafy`.
Methods not listed here are forwarded to `client()`. None of these methods sends a request by itself.

| Method | Returns |
| --- | --- |
| `client()` | The `AssinafyClient` of your own workspace. Injecting `AssinafyClient` gives the same instance |
| `forBearer(string $accessToken, string $accountId)` | A client for a workspace authorized through OAuth |
| `forPublic()` | A client without workspace credentials: signer sessions, public documents, embedded signing |
| `oauth()` | The `OAuthResource` of the configured application: `userinfo()`, discovery and token calls |
| `make(Configuration $configuration)` | A client for any other configuration, such as a second workspace |
| `withFile(UploadedFile\|string $file, callable $callback, ?string $disk = null)` | What the callback returned |

`withFile()` copies the file to a private temporary directory under its original name, passes the
local path to the callback and removes the directory afterwards, even after an exception. A string is
a path on `$disk`, or on the default disk. It works with every method that takes a path:

```php
$result = Assinafy::withFile($request->file('contract'), fn (string $path) => Assinafy::uploadAndRequestSignatures(
    $path,
    [['full_name' => 'Example Signer', 'email' => 'person@example.com']],
    message: 'Please sign this contract',
));
// ['document' => [...], 'assignment' => [...], 'signer_ids' => ['signer-id']]
```

It throws `RuntimeException` when the file cannot be read or copied. Extensions and sizes are checked
by the SDK: `.pdf`, `.doc`, `.docx` or `.odt`, up to 25 MB.

## API resources

| Accessor | Covers |
| --- | --- |
| `accounts()` | Workspaces, theme, logo, usage, identity, statistics, embed origins, notification policy |
| `documents()` | Upload, list, search, rename, cancel, download, tags, templates, verification, watchers |
| `retention()` | Retention period, protected and hidden documents |
| `contracts()` | Terms, renewals, terminations and related documents |
| `envelopes()` | Several documents sent and signed together |
| `signers()` | Contacts |
| `assignments()` | Estimates, signature requests, reminders, replacements, identity reviews, notification history |
| `scheduledSends()` | Scheduled requests |
| `templates()`, `fields()`, `tags()`, `teams()` | Templates, field definitions, tags and teams |
| `webhooks()` | Endpoints, secrets, event types and delivery history |
| `users()` | Profile, statistics and personal notification preferences |
| `embeddedSigning()` | Signing sessions for an iframe |
| `signerSession()`, `signerDocuments()` | What a signer does with their access code; use them on `forPublic()` |

Single resources return the `data` of the response. Lists keep the envelope and add `pagination`:

```php
Assinafy::documents()->list(page: 1, perPage: 20);
// [
//     'status' => 200,
//     'message' => '',
//     'data' => [['id' => 'document-id', 'name' => 'agreement.pdf', 'status' => 'certificated', ...]],
//     'pagination' => ['current_page' => 1, 'page_count' => 1, 'per_page' => 20, 'total_count' => 1],
// ]
```

## Webhook route

`POST /assinafy/webhook`, named `assinafy.webhook`. Request:

```http
POST /assinafy/webhook HTTP/1.1
Content-Type: application/json
webhook-id: message-id
webhook-timestamp: 1788264000
webhook-signature: v1,<base64-signature>

{
  "id": 42,
  "event": "signer_signed_document",
  "message": null,
  "subject": {"id": "signer-id", "type": "Signer", "name": "Example Signer"},
  "origin": {"ip": "203.0.113.10", "user-agent": "Example/1.0"},
  "account_id": "account-id",
  "created_at": 1788264000,
  "object": {"id": "document-id", "type": "Document", "name": "agreement.pdf"},
  "payload": {"signer_full_name": "Example Signer"}
}
```

| Response | Meaning |
| --- | --- |
| `204` | The listeners ran, or this `webhook-id` was already handled |
| `400` | The signature is valid but the body is not JSON |
| `401` | The signature is missing or wrong, or the timestamp is more than five minutes away |
| `500` | A synchronous listener failed; the next attempt runs the listeners again |

The signature is checked with `webhook.secret` and, when an OAuth application is configured, with the
secrets stored for the workspace named in the body. Create endpoints with `signingEnabled: true`:
unsigned deliveries are refused.

The route dispatches `Assinafy\Laravel\Events\WebhookReceived`:

| Property | Type | Contents |
| --- | --- | --- |
| `$webhookId` | `string` | The `webhook-id` header |
| `$type` | `?string` | The event name; see the `EVENT_*` constants of `WebhookResource` |
| `$accountId` | `?string` | The workspace the event belongs to |
| `$event` | `array` | The complete body shown above |

Handled IDs are kept per workspace in the default cache store for eight days. A malformed secret is reported
and skipped. Use a store shared by all servers.
A queued listener receives the event in its job payload, which can include signers' personal data.

## `OAuthFlow`

`Assinafy\Laravel\OAuthFlow`, resolved from the container. Both calls need a session.

### `redirect(Model $owner, ?array $scopes = null): RedirectResponse`

Creates a new PKCE verifier and `state`, keeps them in the session and redirects to the approval page:

```
https://auth.assinafy.com.br/oauth/authorize
  ?response_type=code
  &client_id=<client-id>
  &redirect_uri=https://app.example.com/assinafy/callback
  &scope=documents:read documents:write offline_access
  &state=<state>
  &code_challenge=<code-challenge>
  &code_challenge_method=S256
  &resource=https://api.assinafy.com.br
```

Throws `ValidationException` when the client ID, redirect URI or scopes are missing or invalid.

### `connect(Request $request, Model $owner): AssinafyConnection`

Takes the callback `?code=…&state=…&iss=https://auth.assinafy.com.br` and the owner given to
`redirect()`, checks `state`, `iss` and the owner, then sends:

```php
// POST /oauth/token
['grant_type' => 'authorization_code', 'code' => '<authorization-code>',
 'redirect_uri' => 'https://app.example.com/assinafy/callback', 'code_verifier' => '<code-verifier>',
 'client_id' => '<client-id>', 'client_secret' => '<client-secret>', 'resource' => 'https://api.assinafy.com.br']
// ['access_token' => '<access-token>', 'token_type' => 'Bearer', 'expires_in' => 3600,
//  'scope' => 'documents:read documents:write', 'refresh_token' => '<refresh-token>']

// GET /accounts, with the new token
// ['data' => [['id' => 'account-id', ...]]]
```

It stores the connection for `$owner`, or replaces the tokens of the existing one for that owner and
workspace. The attempt can be used once, whether or not it succeeds.

| Exception | Cause |
| --- | --- |
| `ValidationException` | `state`, `iss` or the owner does not match, or no attempt is in progress |
| `ApiException`, message `access_denied` | The user declined |
| `ApiException`, message `invalid_grant` | The code expired (60 seconds) or was already used |
| `NetworkException` | Transport failure; start again |

## `AssinafyConnection`

Eloquent model `Assinafy\Laravel\Models\AssinafyConnection`, table `assinafy_connections`. Publish the
migration with `php artisan vendor:publish --tag=assinafy-migrations`.

| Attribute | Type | Notes |
| --- | --- | --- |
| `owner` | relation | The user or team given to `connect()` |
| `account_id` | `string` | The connected workspace |
| `access_token`, `refresh_token` | encrypted | Hidden from arrays and JSON |
| `scopes` | `list<string>` | What was actually granted |
| `expires_at` | `Carbon` | Expiry of the access token |
| `webhook_endpoint_id`, `webhook_secret` | nullable | Set by `enableWebhooks()`; the secret is encrypted and hidden |

Encryption uses `APP_KEY`. Keep the previous key in `APP_PREVIOUS_KEYS` when rotating it.

### `client(): AssinafyClient`

Returns a client for the workspace. When the access token expires within 60 seconds it first takes a
cache lock, reads the record again and, if another process has not renewed it, sends:

```php
// POST /oauth/token
['grant_type' => 'refresh_token', 'refresh_token' => '<refresh-token>',
 'client_id' => '<client-id>', 'client_secret' => '<client-secret>']
// ['access_token' => '<new-access-token>', 'token_type' => 'Bearer', 'expires_in' => 3600,
//  'scope' => 'documents:read documents:write', 'refresh_token' => '<new-refresh-token>']
```

Refresh tokens are single use, so the lock needs a cache store shared by all servers. A connection
expires after 30 days without a renewal. After a transport failure the stored token is kept and the next
call tries again; if the server had already replaced it, that call ends in `ReconnectRequiredException`. Throws `ReconnectRequiredException` when it cannot be
renewed, `LockTimeoutException` when another renewal does not finish in time.

### `enableWebhooks(string $email, array $events): void`

Creates a signed endpoint for `route('assinafy.webhook')` and stores its secret, or updates the events
and email of the one already created. Needs the `webhooks:write` scope and a public HTTPS URL.

```php
// POST /accounts/account-id/webhooks/endpoints
['url' => 'https://app.example.com/assinafy/webhook', 'email' => 'ops@example.com',
 'events' => ['document_ready'], 'name' => 'Example App', 'is_active' => true, 'signing_enabled' => true]
// ['id' => 'endpoint-id', 'url' => 'https://app.example.com/assinafy/webhook', 'is_active' => true,
//  'signing_enabled' => true, 'secret' => 'whsec_<base64-key>', ...]
```

A workspace holds one endpoint, or up to three on paid plans, each with its own URL. Owners who
connected the same workspace share one endpoint, so the last call sets its events. An endpoint left at this
URL by an earlier connection is replaced.

### `disconnect(): void`

Deletes the webhook endpoint unless another owner still uses it, revokes the token and deletes the record:

```php
// DELETE /accounts/account-id/webhooks/endpoints/endpoint-id
// POST /oauth/revoke
['token' => '<refresh-token>', 'client_id' => '<client-id>', 'client_secret' => '<client-secret>']
```

A transport or server failure keeps the record so the call can be repeated.

## Exceptions

| Class | Useful methods |
| --- | --- |
| `Assinafy\SDK\Exceptions\ValidationException` | `getErrors()` |
| `Assinafy\SDK\Exceptions\ApiException` | `getStatusCode()`, `getErrorCode()`, `getResponseData()`, `isRateLimited()`, `getRetryAfter()` |
| `Assinafy\SDK\Exceptions\NetworkException` | `getMessage()` |
| `Assinafy\Laravel\Exceptions\ReconnectRequiredException` | `getPrevious()` |

All extend `Assinafy\SDK\Exceptions\AssinafyException`. Error data can contain personal data: do not
return it to browsers. Missing or malformed configuration throws `InvalidArgumentException`.
