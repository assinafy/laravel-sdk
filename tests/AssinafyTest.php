<?php

declare(strict_types=1);

namespace Assinafy\Laravel\Tests;

use Assinafy\Laravel\Facades\Assinafy;
use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Exceptions\ApiException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

class AssinafyTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    public function test_the_facade_reaches_the_workspace_with_the_api_key(): void
    {
        Http::fake([self::API . 'documents/document-id' => Http::response(['status' => 200, 'data' => ['id' => 'document-id']])]);

        $this->assertSame('document-id', Assinafy::documents()->get('document-id')['id']);
        $this->assertSame(app(AssinafyClient::class), Assinafy::client());
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Api-Key', 'test-key')
            && $request->hasHeader('Accept', 'application/json'));
    }

    public function test_fakes_registered_after_the_client_was_resolved_apply(): void
    {
        $client = Assinafy::client();
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'late']])]);

        $this->assertSame('late', $client->documents()->get('late')['id']);
        Http::assertSentCount(1);
    }

    public function test_stray_requests_are_prevented(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/without a matching fake/');

        Assinafy::documents()->get('document-id');
    }

    public function test_api_errors_keep_their_code_and_retry_delay(): void
    {
        Http::fake(['*' => Http::response(
            ['status' => 429, 'message' => 'Slow down', 'code' => 'FreePlanEmailLimit'],
            429,
            ['Retry-After' => '30']
        )]);

        try {
            Assinafy::documents()->get('document-id');
            $this->fail('No exception');
        } catch (ApiException $e) {
            $this->assertSame([429, 'FreePlanEmailLimit', 30], [$e->getStatusCode(), $e->getErrorCode(), $e->getRetryAfter()]);
        }
    }

    public function test_bearer_and_public_clients_do_not_send_the_api_key(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'x']])]);

        Assinafy::forBearer('token', 'other-account')->signers()->get('signer-id');
        Assinafy::forPublic()->documents()->verify('hash');

        [[$bearer], [$public]] = Http::recorded()->all();
        $this->assertStringContainsString('accounts/other-account/', $bearer->url());
        $this->assertSame(['Bearer token'], $bearer->header('Authorization'));
        $this->assertSame([], $bearer->header('X-Api-Key'));
        $this->assertSame([], $public->header('X-Api-Key') + $public->header('Authorization'));
    }

    public function test_configured_timeouts_apply_to_every_client(): void
    {
        config(['assinafy.timeout' => 7, 'assinafy.connect_timeout' => 3]);
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen[] = [$options['timeout'], $options['connect_timeout']];

            return Http::response(['status' => 200, 'data' => []]);
        });

        Assinafy::documents()->get('document-id');
        Assinafy::forBearer('token', 'account-id')->documents()->get('document-id');
        Assinafy::forPublic()->documents()->verify('hash');
        Assinafy::oauth()->protectedResourceMetadata();

        $this->assertSame(array_fill(0, 4, [7, 3]), $seen);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function signerMethods(): array
    {
        return [
            'email' => [['verification_method' => 'Email', 'notification_methods' => ['Email']]],
            'whatsapp' => [['verification_method' => 'Whatsapp', 'notification_methods' => ['Whatsapp']]],
            'certificate by email' => [['verification_method' => 'DigitalCertificate', 'notification_methods' => ['Email']]],
            'certificate by whatsapp' => [['verification_method' => 'DigitalCertificate', 'notification_methods' => ['Whatsapp']]],
            'identity by email' => [['verification_method' => 'IdDocumentFaceMatchBasic', 'notification_methods' => ['Email']]],
            'identity by whatsapp' => [['verification_method' => 'IdDocumentFaceMatchBasic', 'notification_methods' => ['Whatsapp']]],
        ];
    }

    /** @param  array<string, mixed>  $methods */
    #[DataProvider('signerMethods')]
    public function test_every_verification_and_notification_method_is_requested(array $methods): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'assignment-id']])]);

        Assinafy::assignments()->create('document-id', [['id' => 'signer-id', 'step' => 1] + $methods]);

        Http::assertSent(function (Request $request) use ($methods) {
            $signer = $request->data()['signers'][0];

            return $request->url() === self::API . 'documents/document-id/assignments'
                && $signer['verification_method'] === $methods['verification_method']
                && $signer['notification_methods'] === $methods['notification_methods'];
        });
    }

    public function test_an_uploaded_file_is_sent_under_its_original_name(): void
    {
        Http::fake(['*' => Http::response(['status' => 200, 'data' => ['id' => 'document-id']])]);
        $seen = null;

        $document = Assinafy::withFile(
            UploadedFile::fake()->createWithContent('Contrato março.pdf', self::PDF),
            function (string $path) use (&$seen) {
                $seen = $path;

                return Assinafy::documents()->upload($path);
            }
        );

        $this->assertSame('document-id', $document['id']);
        $this->assertSame('Contrato março.pdf', basename($seen));
        $this->assertDirectoryDoesNotExist(dirname($seen));
        Http::assertSent(fn (Request $request) => str_contains($request->body(), self::PDF));
    }

    public function test_a_file_on_a_disk_is_copied_and_removed_when_the_callback_throws(): void
    {
        Storage::fake('contracts')->put('2026/lease.pdf', self::PDF);
        $seen = null;

        try {
            Assinafy::withFile('2026/lease.pdf', function (string $path) use (&$seen) {
                $seen = $path;
                $this->assertSame(self::PDF, file_get_contents($path));
                throw new \LogicException('stop');
            }, 'contracts');
        } catch (\LogicException) {
        }

        $this->assertSame('lease.pdf', basename((string) $seen));
        $this->assertDirectoryDoesNotExist(dirname($seen));
    }

    public function test_hostile_file_names_stay_inside_the_temporary_directory(): void
    {
        $upload = UploadedFile::fake()->createWithContent('a.pdf', self::PDF);

        foreach (["../../evil\0.pdf", '..\\..\\evil.pdf', str_repeat('é', 400) . '.pdf', '.pdf', '..'] as $name) {
            $file = new UploadedFile($upload->getPathname(), $name, test: true);
            Assinafy::withFile($file, function (string $path) {
                $this->assertFileExists($path);
                $this->assertMatchesRegularExpression('/^assinafy-\w{40}$/', basename(dirname($path)));
            });
        }
    }

    public function test_a_missing_disk_file_is_reported(): void
    {
        Storage::fake('contracts');
        $this->expectException(\RuntimeException::class);

        Assinafy::withFile('missing.pdf', fn () => null, 'contracts');
    }
}
