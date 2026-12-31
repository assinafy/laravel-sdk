# Assinafy Laravel SDK

*Português · [Read in English](README.en.md)*

Pacote Laravel para assinatura eletrônica com a [Assinafy](https://www.assinafy.com.br). Usa a
[API Assinafy v1](https://api.assinafy.com.br/v1/docs) e é construído sobre o
[`assinafy/php-sdk`](https://github.com/assinafy/php-sdk). Acrescenta cliente e facade configurados,
suporte a `Http::fake()`, envio de arquivos da requisição e dos discos de storage, uma rota de webhook
que verifica assinaturas e conexões OAuth com tokens criptografados e renovados automaticamente.

Compatível com PHP 8.3–8.6 e Laravel 12 e 13. Nenhum dos dois possui edição LTS; use a versão mais recente em projetos novos.

| Documento | Conteúdo |
| --- | --- |
| [docs/REFERENCE.md](docs/REFERENCE.md) | Todas as classes, métodos, configurações e payloads deste pacote (em inglês) |
| [Referência do SDK PHP](https://github.com/assinafy/php-sdk/blob/main/docs/API_REFERENCE.md) | Todos os métodos da API, com requisição e resposta (em inglês) |

## Instalação

```bash
composer require assinafy/laravel-sdk
```

Escolha como autenticar. A aplicação pode usar um dos modos ou ambos:

| | Chave de API | OAuth 2 |
| --- | --- | --- |
| Atua em | Seu próprio workspace | Workspaces conectados pelos seus clientes |
| Cliente | `Assinafy::documents()` | `$connection->client()->documents()` |
| Configuração | As duas variáveis abaixo | [Conecte os workspaces dos seus clientes](#oauth-conecte-os-workspaces-dos-seus-clientes) |

```dotenv
ASSINAFY_API_KEY=
ASSINAFY_ACCOUNT_ID=
```

Crie a chave de API no aplicativo Assinafy. Os métodos de documentos são os mesmos nos dois modos. Para
alterar outras opções, publique a configuração:

```bash
php artisan vendor:publish --tag=assinafy-config
```

## Fluxo completo de um documento

O fluxo é: envio → preparação → signatário → estimativa → solicitação → assinatura → certificação → download.

```php
use Assinafy\Laravel\Facades\Assinafy;
use Assinafy\SDK\Resources\AssignmentResource;

// 1. Envie o arquivo da requisição e aguarde as páginas.
$request->validate(['contract' => 'required|file|mimes:pdf,doc,docx,odt|max:25600']);

$document = Assinafy::withFile(
    $request->file('contract'),
    fn (string $path) => Assinafy::documents()->upload($path),
);
Assinafy::documents()->waitUntilReady($document['id']);

// 2. Reaproveite ou crie o signatário.
$signer = Assinafy::signers()->findByEmail($email)
    ?? Assinafy::signers()->create('Signatário Exemplo', $email);

// 3. Estime antes de enviar.
$signers = [[
    'id' => $signer['id'],
    'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
    'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
    'step' => 1,
]];
$estimate = Assinafy::assignments()->estimateCost($document['id'], $signers);
abort_unless($estimate['has_sufficient_resources'], 402, $estimate['message'] ?? 'Saldo insuficiente');

// 4. Solicite as assinaturas sem gastar mais do que a estimativa.
$assignment = Assinafy::assignments()->create($document['id'], $signers, options: [
    'message' => 'Revise e assine, por favor.',
    'expires_at' => now()->addDays(30)->toIso8601String(),
    'max_total_credits' => $estimate['total_credits'],
]);
```

O signatário recebe o link e assina. Quando o [webhook](#webhooks) `document_ready` chegar,
armazene o arquivo assinado:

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

`waitUntilReady()` bloqueia por até um minuto: execute o fluxo em um job na fila. Salve cada ID assim que
for criado, para que uma nova tentativa continue dali. `withFile()` também lê de um disco:

```php
Assinafy::withFile('contracts/lease.pdf', fn (string $path) => Assinafy::documents()->upload($path), disk: 's3');
```

Você pode injetar o cliente em vez de usar a facade:

```php
use Assinafy\SDK\AssinafyClient;

public function __construct(private readonly AssinafyClient $assinafy) {}
```

## Métodos de assinatura e notificação

Cada signatário tem um método de verificação e um de notificação. Se um for omitido, ele é
deduzido do outro; se ambos forem omitidos, vale o e-mail.

| `verification_method` | `notification_methods` | Requisitos |
| --- | --- | --- |
| `Email` | `Email` | Um endereço de e-mail |
| `Whatsapp` | `Whatsapp` | Um telefone e um plano elegível |
| `DigitalCertificate` | `Email` ou `Whatsapp` | Certificado ICP-Brasil, CPF ou CNPJ em `government_id`, método `virtual`, sozinho na etapa |
| `IdDocumentFaceMatchBasic` | `Email` ou `Whatsapp` | Documento de identidade e verificação facial, CPF em `government_id` |

Os preços dependem do plano: `estimateCost()` retorna o total exato. Para lembrar um signatário:

```php
$cost = Assinafy::assignments()->estimateResendCost($documentId, $assignmentId, $signerId);
Assinafy::assignments()->resend($documentId, $assignmentId, $signerId);
$history = Assinafy::assignments()->notificationHistory($documentId);
```

Aprovadores, ordem de assinatura, campos posicionados, envelopes, modelos, envios agendados e assinatura
incorporada funcionam pela mesma facade. Veja o
[guia de entrega aos signatários](https://github.com/assinafy/php-sdk/blob/main/docs/SIGNER_DELIVERY.md).

## Webhooks

O pacote recebe entregas assinadas em `POST /assinafy/webhook`, fora do grupo `web`, portanto não é
preciso exceção de CSRF. Crie o endpoint uma vez, por exemplo no `php artisan tinker`:

```php
$endpoint = Assinafy::webhooks()->createEndpoint(
    url: route('assinafy.webhook'),
    email: 'ops@example.com',
    events: ['document_ready', 'signer_signed_document', 'signer_rejected_document'],
    name: config('app.name'),
    signingEnabled: true,
);
$endpoint['secret']; // coloque em ASSINAFY_WEBHOOK_SECRET
```

Depois, escute o evento:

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
        // Consulte o documento novamente e armazene o arquivo assinado.
    }
}
```

Uma assinatura inválida responde `401`. Cada `webhook-id` é despachado uma vez; use um cache compartilhado
por todos os servidores. As entregas podem chegar fora de ordem, então consulte o estado atual na API.

## OAuth: conecte os workspaces dos seus clientes

Use OAuth quando outras pessoas conectam o próprio workspace à sua aplicação. Para o seu workspace,
a chave de API basta. Registre a aplicação no aplicativo Assinafy e defina:

```dotenv
ASSINAFY_CLIENT_ID=
ASSINAFY_CLIENT_SECRET=
ASSINAFY_REDIRECT_URI=https://app.example.com/assinafy/callback
```

```bash
php artisan vendor:publish --tag=assinafy-migrations
php artisan migrate
```

Adicione duas rotas. A URI de redirecionamento deve ser idêntica à registrada:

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

            return redirect('/settings')->with('error', 'O workspace não foi conectado.');
        }

        return redirect('/settings');
    });
});
```

Depois, atue no workspace conectado:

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

- `client()` renova o token quando necessário, um processo por vez. Chame-o a cada requisição ou job e
  fora de transações de banco: um rollback perderia o refresh token renovado.
- Um `401` da API significa que o cliente revogou a aplicação: peça que conecte novamente.
- `$connection->enableWebhooks('ops@example.com', ['document_ready'])` entrega os eventos do workspace
  na mesma rota, assinados com um segredo próprio. Exige o escopo `webhooks:write`.
- `$connection->disconnect()` remove o endpoint de webhook, revoga os tokens e apaga o registro.

Cada conexão cobre um workspace. Os escopos padrão são `documents:read`, `documents:write` e
`offline_access`; passe outros em `redirect($user, [...])` ou altere-os na configuração.

## Erros

| Exceção | Quando |
| --- | --- |
| `Assinafy\SDK\Exceptions\ValidationException` | Entrada recusada antes da requisição, ou retorno OAuth inválido |
| `Assinafy\SDK\Exceptions\ApiException` | A API recusou: veja `getStatusCode()` e `getErrorCode()` |
| `Assinafy\SDK\Exceptions\NetworkException` | Tempo esgotado ou falha de conexão |
| `Assinafy\Laravel\Exceptions\ReconnectRequiredException` | A conexão OAuth não pode mais ser renovada |

Todas estendem `AssinafyException`. Em um job, aguarde o tempo pedido pela API:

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

Após um timeout, repita a criação com a mesma `idempotencyKey` e nada será criado em duplicidade.

## Testes da sua aplicação

As requisições passam pelos fakes HTTP do Laravel:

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

## Contribuição

```bash
composer install
composer fix     # Pint + PHPCBF
composer check   # validação, Pint, PHPCS (PSR-12), análise estática, testes e auditoria de dependências
```

Os testes não acessam a rede. Veja o [changelog](CHANGELOG.md). Licença [MIT](LICENSE).
