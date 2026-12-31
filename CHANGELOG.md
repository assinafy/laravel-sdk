# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - 2026-12-31

### Added

- Configured `AssinafyClient` in the container and an `Assinafy` facade for every API resource.
- Support for `Http::fake()`, `Http::assertSent()` and `Http::preventStrayRequests()`.
- `Assinafy::withFile()` to send uploaded files and files on any storage disk under their own name.
- Webhook route that verifies signatures and dispatches `WebhookReceived` once per delivery.
- `OAuthFlow` to connect customers' workspaces with PKCE, `state` and issuer checks.
- `AssinafyConnection` model with encrypted tokens, automatic renewal, per-workspace webhooks and
  disconnection.
- Support for PHP 8.3–8.6 and Laravel 12 and 13.
