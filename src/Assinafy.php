<?php

declare(strict_types=1);

namespace Assinafy\Laravel;

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Http\GuzzleHttpClient;
use Assinafy\SDK\Http\HttpClientInterface;
use Assinafy\SDK\Resources\OAuthResource;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\ForwardsCalls;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds Assinafy clients from the application's configuration.
 *
 * Methods it does not define are forwarded to {@see self::client()}, so the facade reaches every
 * resource of the SDK: `Assinafy::documents()`, `Assinafy::assignments()`, `Assinafy::webhooks()`.
 * Every client sends through a transport that honours `Http::fake()` and `Http::preventStrayRequests()`.
 *
 * @mixin AssinafyClient
 */
class Assinafy
{
    use ForwardsCalls;

    private ?AssinafyClient $client = null;

    public function __construct(
        private readonly Repository $config,
        private readonly Factory $http,
        private readonly LogManager $log,
    ) {
    }

    /**
     * The client for your own workspace, authenticated with `assinafy.api_key`. Makes no request.
     *
     * ```php
     * $document = Assinafy::client()->documents()->get('document-id');
     * ```
     *
     * @throws \InvalidArgumentException when the API key or account ID is not configured
     */
    public function client(): AssinafyClient
    {
        return $this->client ??= $this->make(Configuration::fromArray((array) $this->config->get('assinafy')));
    }

    /**
     * A client for a workspace authorized through OAuth. Makes no request.
     *
     * Stored connections renew their own token: prefer {@see Models\AssinafyConnection::client()}.
     *
     * @throws \InvalidArgumentException on an empty token or account ID
     */
    public function forBearer(#[\SensitiveParameter] string $accessToken, string $accountId): AssinafyClient
    {
        return $this->make(Configuration::forBearer(
            $accessToken,
            $accountId,
            $this->baseUrl(),
            (int) $this->config->get('assinafy.timeout'),
            (int) $this->config->get('assinafy.connect_timeout'),
        ));
    }

    /**
     * A client that carries no workspace credential, for signer sessions, public documents and
     * embedded signing. Makes no request.
     *
     * ```php
     * $verification = Assinafy::forPublic()->documents()->verify($signatureHash);
     * ```
     */
    public function forPublic(): AssinafyClient
    {
        return $this->make(Configuration::forPublic($this->baseUrl()));
    }

    /**
     * The OAuth endpoints for the application in `assinafy.oauth`. Makes no request.
     *
     * {@see OAuthFlow} runs the whole flow; use this for `userinfo()` and discovery.
     *
     * @throws ValidationException when no client ID is configured
     */
    public function oauth(): OAuthResource
    {
        $client = $this->forPublic();

        return new OAuthResource(
            $client->getHttpClient(),
            $client->getConfig(),
            $client->getLogger(),
            (string) $this->config->get('assinafy.oauth.client_id'),
            $this->config->get('assinafy.oauth.client_secret') ?: null,
            fn (string $origin): HttpClientInterface => $this->transport(Configuration::forPublic($origin)),
        );
    }

    /**
     * A client for any other configuration, such as a second workspace of your own. Makes no request.
     *
     * ```php
     * $client = Assinafy::make(new Configuration($apiKey, 'account-id'));
     * ```
     */
    public function make(#[\SensitiveParameter] Configuration $configuration): AssinafyClient
    {
        return new AssinafyClient($configuration, $this->transport($configuration), $this->logger());
    }

    /**
     * Give a callback the local path of an uploaded file or of a file on a storage disk.
     *
     * The API takes the document's name and type from the file name, which PHP's temporary uploads
     * lack. The file is copied to a private temporary directory that is removed afterwards, even
     * when the callback throws.
     *
     * ```php
     * $document = Assinafy::withFile(
     *     $request->file('contract'),
     *     fn (string $path) => Assinafy::documents()->upload($path),
     * );
     * ```
     *
     * @template TReturn
     *
     * @param  UploadedFile|string  $file  an uploaded file, or a path on `$disk`
     * @param  callable(string): TReturn  $callback  receives the absolute local path
     * @param  string|null  $disk  the disk holding a string path; the default disk when null
     * @return TReturn what the callback returned
     *
     * @throws \RuntimeException when the file cannot be read or copied
     */
    public function withFile(UploadedFile|string $file, callable $callback, ?string $disk = null): mixed
    {
        $source = $file instanceof UploadedFile
            ? @fopen($file->getPathname(), 'rb')
            : Storage::disk($disk)->readStream($file);
        if (!is_resource($source)) {
            throw new \RuntimeException('The file could not be read');
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'assinafy-' . Str::random(40);

        try {
            File::makeDirectory($directory, 0700);
            $path = $directory . DIRECTORY_SEPARATOR . self::fileName(
                $file instanceof UploadedFile ? $file->getClientOriginalName() : $file
            );
            if (file_put_contents($path, $source) === false) {
                throw new \RuntimeException('The file could not be copied');
            }

            return $callback($path);
        } finally {
            fclose($source);
            File::deleteDirectory($directory);
        }
    }

    /**
     * Forward to the configured workspace client.
     *
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->client(), $method, $parameters);
    }

    /** Keep the last path segment, without control characters, within common file-system limits. */
    private static function fileName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $name)));
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = trim(mb_strcut(pathinfo($name, PATHINFO_FILENAME), 0, 200), '. ');

        return ($stem === '' ? 'document' : $stem) . ($extension === '' ? '' : '.' . mb_strcut($extension, 0, 10));
    }

    private function baseUrl(): string
    {
        return (string) $this->config->get('assinafy.base_url');
    }

    private function logger(): LoggerInterface
    {
        $channel = $this->config->get('assinafy.log_channel');

        return filled($channel) ? $this->log->channel($channel) : new NullLogger();
    }

    /** The SDK transport, with Laravel's HTTP fakes placed in front of the network. */
    private function transport(#[\SensitiveParameter] Configuration $configuration): HttpClientInterface
    {
        // Public configurations carry no timeouts of their own.
        [$timeout, $connectTimeout] = $configuration->isPublic()
            ? [(int) $this->config->get('assinafy.timeout'), (int) $this->config->get('assinafy.connect_timeout')]
            : [$configuration->getTimeout(), $configuration->getConnectTimeout()];

        $stack = HandlerStack::create();
        $stack->push(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            // Built per request so fakes registered after the client was resolved still apply.
            $pending = $this->http->createPendingRequest();
            // Laravel's own client always sets these, and its fakes read them.
            $options += ['laravel_data' => [], 'on_stats' => static fn () => null];

            return $pending->buildRecorderHandler()($pending->buildStubHandler()($handler))($request, $options);
        });

        return new GuzzleHttpClient($configuration, $this->logger(), new Client([
            'handler' => $stack,
            'base_uri' => $configuration->getBaseUrl() . '/',
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]));
    }
}
