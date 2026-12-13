<p align="center"><img src="https://doc.infinovae.net/logo.svg" alt="Infinovae" width="96"></p>

# infinovae/infinovae-php

The PHP client for the [Infinovae](https://www.infinovae.com) REST API.

- **Every public operation, as a method**: `$client->invoice->list()`,
  `$client->invoice->validate($id, $body)`, `$client->thirdparty->customers->create($body)`: more than
  4,000 operations in over 120 modules, named after the API's `operationId`s, with their parameters, bodies and
  answers described as PHPDoc array shapes from Infinovae's public OpenAPI contract, for PHPStan,
  Psalm and your IDE.
- **The tedious parts handled**: retries on `429` and `503` (honouring `Retry-After`), an
  `Idempotency-Key` on every POST, refusals as typed exceptions, pages walked for you, files both
  ways, exact money arithmetic, webhook signature verification.
- **PSR-18**: Guzzle, Symfony HttpClient or any PSR-18 client. PHP 8.1 or later; works in
  Laravel, Symfony, WordPress, PrestaShop, a Dolibarr module or a plain script.

```sh
composer require infinovae/infinovae-php
# with an HTTP client, if your project has none:
composer require infinovae/infinovae-php guzzlehttp/guzzle
```

## Quick start

```php
use Infinovae\Client;

$infinovae = new Client(
    baseUrl: 'https://erp.example.com', // your installation; /api/v1 is added
    token: getenv('INFINOVAE_TOKEN') ?: null, // inv_…
);

$page = $infinovae->invoice->list(['status' => 'validated', 'late' => true]);
echo "{$page['meta']['total']} late invoices\n";

$invoice = $infinovae->invoice->validate($draft['id'], ['version' => $draft['version']])['data'];
```

How the methods are named: an operation `invoice.lines.list` is `$client->invoice->lines->list(...)`.
The arguments are, in order:

1. the path parameters (`$id`, then any other `{param}` of the route);
2. the body (an array) for an operation that takes one, otherwise the query parameters (an array);
3. options: `['query' => …, 'idempotencyKey' => …, 'headers' => […], 'maxRetries' => …]`, where
   `query` is for an operation that takes both a body and query parameters.

Answers are arrays, decoded from the JSON as it comes (`null` for a `204`, a `File` for a
download). Each method's documentation shows its route and the permission the token needs
(`POST /invoices/{id}/validate` · `invoice:validate`), and its array shapes.

A few names PHP could not take as they are:

- a segment starting with a digit gets `_` before it: `realestate.results.2044.get` is
  `$client->realestate->results->_2044->get()`;
- an operation that is also a namespace is both a method and a property of the same name:
  `$client->invoice->deposits($id, $body)` and `$client->invoice->deposits->…`;
- PHP keywords are fine as method names (`list()`, `print()`, `clone()`), as PHP 8 allows.

For anything the facade does not cover, `$client->request($method, $path, ['query' => …, 'json' =>
…, 'multipart' => …])` calls any route under `/api/v1`.

## Authentication

Create a token in Infinovae under **Settings › API › New token**: choose its rights, the entities
it reaches, the addresses allowed and its calls per minute. It is shown once: copy it into your
program's configuration. See [Create and follow tokens](https://doc.infinovae.net/en/api/jetons.html)
in the guide.

```php
new Client(baseUrl: $url, token: 'inv_…');
// or a function, asked on every call, to read it from a secret store:
new Client(baseUrl: $url, token: fn (): string => $secrets->get('infinovae'));
```

> **Never send a token to a browser.** A token acts in its owner's name, with their rights. Keep
> it in your server's configuration (an environment variable, a secret store), never in a page,
> a JavaScript file or a repository.

## Errors

A refusal throws an `InfinovaeException` built from the API's `application/problem+json` answer,
as the subclass of its status:

```php
use Infinovae\Exception\ConflictException;
use Infinovae\Exception\InfinovaeException;

try {
    $infinovae->invoice->validate($id, ['version' => $version]);
} catch (ConflictException $error) {
    // 409: read the invoice again, and retry
} catch (InfinovaeException $error) {
    $error->status;     // 403
    $error->code;       // 'auth.forbidden': stable, machine-readable, what to test (also getCode())
    $error->detail;     // the variable part: a permission, a field, a value; never a sentence
    $error->errors;     // [['path' => …, 'code' => …, 'message' => …]] for 'request.validation_failed'
    $error->retryAfter; // seconds, on a 429 or a 503
    $error->rateLimit;  // RateLimit: limit, remaining, reset
    $error->requestId;  // the server's request id, to quote when asking for help
    $error->isForbidden(); // also isNotFound(), isConflict(), isValidation(), isRateLimited(), isUnauthorized()
}
```

| Status | Exception |
|---|---|
| 400 | `ValidationException` (field errors), else `BadRequestException` |
| 401 | `AuthenticationException` |
| 403 | `PermissionException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 429 | `RateLimitException` |
| 5xx | `ServerException` |

No answer at all (the network failed, or the call timed out) throws an
`InfinovaeConnectionException` (`timedOut` tells which). Every exception of this library implements
`Infinovae\Exception\ExceptionInterface`. The codes are listed in the guide:
[Error codes](https://doc.infinovae.net/en/api/erreurs.html).

## Pagination

A paged list answers `['data' => […], 'meta' => ['total' => …, 'page' => …, 'limit' => …]]`. Beside
each paged list there is a pager, named after it with `All`, that fetches page after page as you
iterate:

```php
foreach ($infinovae->thirdparty->customers->listAll(['search' => 'sarl']) as $customer) {
    echo $customer['name'], "\n";
}

$drafts = $infinovae->invoice->listAll(['status' => 'draft'])->toArray(); // mind long lists
```

Nothing is fetched until you iterate, and each `foreach` starts again from the first page. Lists
the contract marks `x-list: false` are answered whole and have no pager.

## Retries and timeouts

| Answer | Retried |
|---|---|
| `429 Too Many Requests` | always: it is refused before anything runs. Waits `Retry-After` |
| `503 Service Unavailable` | when the request may be sent twice: GET, PUT, DELETE, or any request carrying an `Idempotency-Key` (every POST does) |
| no answer (network failure, timeout) | same as 503 |

Waits double from 0.5 s up to 8 s, with jitter; a `Retry-After` above `maxRetryAfterSeconds`
(default 60) is not waited for: the exception is thrown with `retryAfter` set.

```php
new Client(baseUrl: $url, token: $token, maxRetries: 2, timeout: 60.0, maxRetryAfterSeconds: 60);
$infinovae->invoice->list([], ['maxRetries' => 0]);
```

`timeout` (seconds, per attempt) applies to the HTTP client the library builds: Guzzle, else
Symfony HttpClient, when installed; else the PSR-18 client found by
[php-http/discovery](https://docs.php-http.org/en/latest/discovery.html), with its own timeout.
Passing your own client (`httpClient:`, with `requestFactory:` and `streamFactory:` if you like),
set its timeout yourself:

```php
new Client(baseUrl: $url, token: $token, httpClient: new \GuzzleHttp\Client(['timeout' => 30, 'proxy' => $proxy]));
```

The token's rate, as the last answer said it (`X-RateLimit-Limit`, `-Remaining`, `-Reset`), is in
`$infinovae->getRateLimit()`. `onResponse:` is called with a `ResponseInfo` on every answer,
retries included, to log or measure.

## Idempotency

Every POST is sent with an `Idempotency-Key` of its own (a random UUID), kept across retries: if
an answer is lost and the request sent again, Infinovae answers it as the first time instead of
creating the record twice. Pass your own key to make a retry safe across processes (a queue job
started again), or `false` to send none:

```php
$infinovae->invoice->create($body, ['idempotencyKey' => "order-{$order->id}"]);
```

PUT, PATCH and DELETE take a key too when you give one. Keys are kept 7 days by the server; a
refused request is not kept, so it is tried again when re-sent.

## Money

Infinovae keeps amounts as integers in minor units at a fixed scale: amounts 2, unit prices 5,
quantities 3, rates 4 (`12.34` is `1234`). The contract marks money fields `x-money` and quantity
fields `x-quantity`; the generated documentation of a method names the fields of its body that are
amounts or quantities, with their scale. The helpers never go through a float:

```php
use Infinovae\Money;
use Infinovae\Scale;
use function Infinovae\fromMinor;
use function Infinovae\toMinor;

toMinor('123.45', 2);                // 12345
toMinor('0.0125', Scale::UNIT_PRICE); // 1250
toMinor('1.005', 2);                 // throws: more decimals than the scale (pass Money::HALF_AWAY to round)
fromMinor(12345, 2);                 // '123.45'

$total = Money::fromMinor($invoice['totals']['gross'], Scale::AMOUNT);
(string) $total->add(Money::parse('0.10', 2)); // exact
$total->format('fr-FR', 'EUR');                // '1 234,50 €' (needs ext-intl)
```

Amounts are taken as strings (or integers of whole units), never as floats. An operation that
would go past PHP's integer range throws rather than losing digits. Send `toMinor()` to the API:
a `Money` object turns into its decimal string in JSON.

## Files

Downloads (PDFs, exports, attachments) answer a `File`:

```php
$pdf = $infinovae->invoice->pdf->get($invoice['id']);
$pdf->filename;    // from Content-Disposition, e.g. 'FA2612-0001.pdf'
$pdf->contentType; // 'application/pdf'
$pdf->contents();  // the bytes; or $pdf->stream(), a PSR-7 stream
$pdf->saveTo('/var/invoices/' . basename($pdf->filename ?? 'invoice.pdf')); // chunk by chunk
```

Uploads take an `Upload`, an `SplFileInfo`, an open stream or a PSR-7 stream:

```php
use Infinovae\Upload;

$infinovae->invoice->attachments->create($invoice['id'], ['file' => Upload::fromPath('/scans/scan.pdf')]);
$infinovae->invoice->attachments->create($invoice['id'], [
    'file' => Upload::fromString($bytes, 'scan.pdf', 'application/pdf'),
]);
$infinovae->invoice->attachments->create($invoice['id'], ['file' => fopen('/scans/scan.pdf', 'rb')]);
```

A plain string is sent as text, never read as a path. The upload is held in memory while sent
(attachments are limited in size by the server anyway).

## Webhooks

Infinovae signs each delivery: `x-infinovae-signature` is `v1=` followed by the HMAC-SHA256 of
`<x-infinovae-timestamp>.<raw body>` keyed with the webhook's secret. `Webhook::verify()` checks it
in constant time (`hash_equals`), refuses a timestamp more than 5 minutes away, and returns the
delivery:

```php
use Infinovae\Exception\WebhookVerificationException;
use Infinovae\Webhook;

try {
    // The raw body: the signature is on the exact bytes received.
    $event = Webhook::verify(file_get_contents('php://input'), $_SERVER, (string) getenv('INFINOVAE_WEBHOOK_SECRET'));
    // tolerance: 300 seconds by default (4th argument)
} catch (WebhookVerificationException $error) {
    http_response_code(401); // $error->code says why: 'bad_signature', 'timestamp_out_of_tolerance'…
    exit;
}
http_response_code(200); // answer fast; long work afterwards
if (alreadyProcessed($event->delivery)) { // the same delivery may come twice
    exit;
}
handle($event->event, $event->data(), $event->record());
```

The headers are taken as `$_SERVER`, `getallheaders()` or a framework's `$request->headers->all()`,
their names in any case; `Webhook::verifyRequest()` takes a PSR-7 request. In Laravel:

```php
Route::post('/infinovae/webhook', function (Request $request) {
    try {
        $event = Webhook::verify($request->getContent(), $request->headers->all(), config('services.infinovae.webhook_secret'));
    } catch (WebhookVerificationException) {
        return response()->noContent(401);
    }
    if (Cache::add("infinovae-delivery:{$event->delivery}", true, now()->addDays(3))) {
        HandleInfinovaeEvent::dispatch($event->event, $event->payload);
    }
    return response()->noContent(200);
});
```

In Symfony, the same in a controller: `Webhook::verify($request->getContent(),
$request->headers->all(), $this->secret)` (see [`examples/webhook-symfony.php`](examples/webhook-symfony.php)).
See [Verify the deliveries' signature](https://doc.infinovae.net/en/webhook/signature.html) and
[the events](https://doc.infinovae.net/en/webhook/evenements.html).

## Static analysis and IDEs

The generated classes describe every body, query and answer as an array shape; the contract's
named schemas are type aliases of `Infinovae\Generated\Schemas`, imported with
`@psalm-import-type` (read by PHPStan and Psalm). PHPStan then checks the keys and values you send,
and knows the type of what you read:

```php
$customer = $infinovae->thirdparty->customers->get($id)['data'];
$customer['name'];   // string
$customer['typo'];   // PHPStan: offset 'typo' does not exist
```

The largest records (an invoice has 67 fields, many with nested shapes) can exceed what PHPStan
follows through an access like `$answer['data']['field']`: it then falls back on a broad type, and
reports nothing wrong rather than something wrong.

## Examples

In [`examples/`](examples): list customers; create a customer, then a quote, and validate it;
issue an invoice and save its PDF; receive webhooks in plain PHP, Laravel or Symfony.

## Versioning

The library's version is the Infinovae version whose public contract it was generated from:
`infinovae/infinovae-php` 0.49.0 is generated from Infinovae 0.49.0 (`Client::VERSION`). Use the
version matching your installation, or an older one: under `/api/v1` nothing a program uses is
removed without being marked `deprecated` for at least two minor versions first, and an
operation's name never changes once published. See
[API versions and removals](https://doc.infinovae.net/en/api/versions.html).

The array shapes follow the contract: new operations and fields come with new versions. Ignore
fields you do not know, and expect values you do not know in enumerations.

## Size

The generated code is about 5.5 MB in 2,314 small classes (0.5 MB compressed): one class per
namespace of the client, loaded only when used. Calling `$client->invoice` loads the `invoice`
classes, not the others; the hand-written layer is about 70 kB.

## For the maintainer: publishing

Packagist publishes from the GitHub repository, with no workflow of ours:

1. create the GitHub repository `infinovae/infinovae-php` and push `main`;
2. on [packagist.org](https://packagist.org), signed in with GitHub, **Submit** the repository URL:
   the package `infinovae/infinovae-php` is created from `composer.json`;
3. let Packagist install its GitHub hook (the Packagist GitHub app, or **Settings › Webhooks** with
   the payload URL and API token shown on the package's page), so each push and tag is picked up.

To release a new Infinovae version: `composer generate` against its contract, set `Client::VERSION`
to it (a test checks they agree), add a CHANGELOG entry, commit, tag `v<version>`, push the tag.
The version comes from the tag (there is none in `composer.json`); the CI checks the tag is
`Client::VERSION`.

## License

[MIT](LICENSE). Infinovae itself is licensed under the AGPL; calling its API from your program does
not make your program a derivative work of it.
