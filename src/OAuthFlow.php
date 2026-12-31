<?php

declare(strict_types=1);

namespace Assinafy\Laravel;

use Assinafy\Laravel\Models\AssinafyConnection;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Exceptions\ValidationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The browser part of OAuth: send a user to approve the application, then store their connection.
 *
 * Both routes need the `web` middleware group and an authenticated user.
 */
class OAuthFlow
{
    private const SESSION_KEY = 'assinafy.oauth';

    public function __construct(private readonly Assinafy $assinafy)
    {
    }

    /**
     * Redirect the browser to the approval page. Makes no request.
     *
     * A new PKCE verifier and `state` are created on every call and kept in the session.
     *
     * Response: `302` to
     * `https://auth.assinafy.com.br/oauth/authorize?response_type=code&client_id=…&redirect_uri=…&scope=…&state=…&code_challenge=…&code_challenge_method=S256&resource=…`
     *
     * @param  Model  $owner  the user or team to connect a workspace for
     * @param  list<string>|null  $scopes  permissions to request; `assinafy.oauth.scopes` when null
     *
     * @throws ValidationException when the client ID, redirect URI or scopes are missing or invalid
     */
    public function redirect(Model $owner, ?array $scopes = null): RedirectResponse
    {
        $transaction = $this->assinafy->oauth()->startAuthorization(
            (string) config('assinafy.oauth.redirect_uri'),
            $scopes ?? (array) config('assinafy.oauth.scopes'),
        );
        session()->put(self::SESSION_KEY, $transaction + ['owner' => self::identify($owner)]);

        return redirect()->away($transaction['authorization_url']);
    }

    /**
     * Handle the browser's return: check `state` and `iss`, exchange the code and store the connection.
     *
     * The stored transaction is consumed on the first call, successful or not. Reconnecting the same
     * workspace for the same owner replaces its tokens and keeps its webhook settings.
     *
     * Request: the callback query, `?code=…&state=…&iss=https://auth.assinafy.com.br`.
     * Calls `POST /oauth/token` and `GET /accounts`.
     *
     * Stored connection:
     * ```php
     * [
     *     'account_id' => 'account-id',
     *     'access_token' => '<access-token>',     // encrypted
     *     'refresh_token' => '<refresh-token>',   // encrypted; null without offline_access
     *     'scopes' => ['documents:read', 'documents:write'],
     *     'expires_at' => '2026-09-01 13:00:00',
     * ]
     * ```
     *
     * @param  Model  $owner  the same user or team given to {@see self::redirect()}
     *
     * @throws ValidationException when `state`, `iss` or the owner does not match, or no attempt is in
     *                             progress
     * @throws ApiException `access_denied` when the user declined;
     *                      `invalid_grant` when the code expired
     * @throws NetworkException on a transport failure
     */
    public function connect(Request $request, Model $owner): AssinafyConnection
    {
        $oauth = $this->assinafy->oauth();
        $transaction = (array) $request->session()->pull(self::SESSION_KEY, []);
        $code = $oauth->handleCallback($request->query(), $transaction);
        if (($transaction['owner'] ?? null) !== self::identify($owner)) {
            throw new ValidationException('The OAuth approval was started for another owner');
        }
        $tokens = $oauth->exchangeCode($code, $transaction);

        $accountId = $this->assinafy->forPublic()->accounts()->list($tokens['access_token'])['data'][0]['id'] ?? null;
        if (!is_string($accountId)) {
            throw new ValidationException('The access token is not linked to a workspace');
        }

        return AssinafyConnection::storeFor($owner, $accountId, $tokens);
    }

    private static function identify(Model $owner): string
    {
        return $owner->getMorphClass() . ':' . $owner->getKey();
    }
}
