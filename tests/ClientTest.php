<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use GuzzleHttp\Psr7\Response;
use Http\Client\Exception\NetworkException;
use Infinovae\Client;
use Infinovae\Exception\AuthenticationException;
use Infinovae\Exception\ConflictException;
use Infinovae\Exception\InfinovaeConnectionException;
use Infinovae\Exception\InfinovaeException;
use Infinovae\Exception\InvalidArgumentException;
use Infinovae\Exception\NotFoundException;
use Infinovae\Exception\PermissionException;
use Infinovae\Exception\RateLimitException;
use Infinovae\Exception\ServerException;
use Infinovae\Exception\ValidationException;
use Infinovae\File;
use Infinovae\RateLimit;
use Infinovae\ResponseInfo;
use Infinovae\Upload;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    private const INVOICE = ['id' => 'inv1', 'ref' => 'FA2612-0001', 'version' => 3];

    // --- requests ---------------------------------------------------------

    public function testSendsTheTokenAddsApiV1AndSerialisesTheQuery(): void
    {
        $this->reply(self::json(['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'limit' => 50]]));
        $answer = $this->client()->invoice->list(['status' => 'validated', 'late' => true, 'page' => 2]);
        self::assertSame(['data' => [], 'meta' => ['total' => 0, 'page' => 1, 'limit' => 50]], $answer);
        $request = $this->lastRequest();
        self::assertSame('https://erp.example.com/api/v1/invoices?status=validated&late=true&page=2', (string) $request->getUri());
        self::assertSame('GET', $request->getMethod());
        self::assertSame('Bearer inv_secret', $request->getHeaderLine('authorization'));
        self::assertSame('', $request->getHeaderLine('idempotency-key'));
        self::assertSame('infinovae-php/' . Client::VERSION, $request->getHeaderLine('user-agent'));
    }

    public function testKeepsABaseUrlThatAlreadyEndsWithApiV1(): void
    {
        self::assertSame('https://erp.example.com/api/v1', $this->client(['baseUrl' => 'https://erp.example.com/api/v1/'])->getBaseUrl());
        self::assertSame('https://erp.example.com/api/v1', $this->client(['baseUrl' => 'https://erp.example.com'])->getBaseUrl());
        $this->expectException(InvalidArgumentException::class);
        $this->client(['baseUrl' => ' ']);
    }

    public function testPutsPathParametersInThePathEncodedAndTheBodyAsJson(): void
    {
        $this->reply(self::json(['data' => self::INVOICE]));
        $answer = $this->client()->invoice->validate('a/b c', ['version' => 3]);
        self::assertSame('FA2612-0001', $answer['data']['ref']);
        $request = $this->lastRequest();
        self::assertSame('https://erp.example.com/api/v1/invoices/a%2Fb%20c/validate', (string) $request->getUri());
        self::assertSame('POST', $request->getMethod());
        self::assertSame('application/json', $request->getHeaderLine('content-type'));
        self::assertSame(['version' => 3], json_decode((string) $request->getBody(), true));
    }

    public function testSendsAnEmptyBodyAsAnObjectAndDatesInIso8601(): void
    {
        $this->reply(self::json(['data' => []]));
        $client = $this->client();
        $client->request('POST', '/things', ['json' => []]);
        self::assertSame('{}', (string) $this->lastRequest()->getBody());
        $client->request('POST', '/things', [
            'json' => ['at' => new \DateTimeImmutable('2026-12-12 11:00:00', new \DateTimeZone('Europe/Paris'))],
            'query' => ['from' => new \DateTimeImmutable('2026-12-01T00:00:00Z'), 'tags' => ['a', 'b'], 'filter' => ['x' => 1]],
        ]);
        self::assertSame('{"at":"2026-12-12T10:00:00.000Z"}', (string) $this->lastRequest()->getBody());
        self::assertSame(
            'from=2026-12-01T00%3A00%3A00.000Z&tags=a&tags=b&filter=%7B%22x%22%3A1%7D',
            $this->lastRequest()->getUri()->getQuery(),
        );
    }

    public function testRefusesAMissingPathParameter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/path parameter "id" is missing/');
        $this->client()->invoice->validate('', ['version' => 1]);
    }

    public function testRefusesAnUnknownOption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/unknown option "timeout"/');
        $this->client()->health->get(['timeout' => 5]);
    }

    public function testTakesTheQueryFromTheOptionsOfAnOperationWithABody(): void
    {
        $this->reply(self::json(['data' => []], 201));
        $this->client()->invoice->attachments->create('inv1', ['file' => Upload::fromString('x', 'x.txt')], ['query' => ['role' => 'image']]);
        self::assertSame('https://erp.example.com/api/v1/invoices/inv1/attachments?role=image', (string) $this->lastRequest()->getUri());
    }

    public function testAsksATokenFunctionOnEachCall(): void
    {
        $this->reply(self::json(['data' => []]));
        $n = 0;
        $client = $this->client(['token' => function () use (&$n): string {
            return 'inv_' . ++$n;
        }]);
        $client->health->get();
        $client->health->get();
        self::assertSame(['Bearer inv_1', 'Bearer inv_2'], array_map(fn (RequestInterface $r) => $r->getHeaderLine('authorization'), $this->requests()));
    }

    public function testNeverCallsAStringToken(): void
    {
        $this->reply(self::json(['data' => []]));
        // A token that happens to name a PHP function is still a token.
        $this->client(['token' => 'phpinfo'])->health->get();
        self::assertSame('Bearer phpinfo', $this->lastRequest()->getHeaderLine('authorization'));
    }

    public function testAnswersNullOn204(): void
    {
        $this->reply(new Response(204));
        $this->client()->alerts->destinations->delete('d1');
        self::assertNull($this->client()->request('DELETE', '/alerts/destinations/d1'));
    }

    public function testMakesRawRequests(): void
    {
        $this->reply(self::json(['ok' => true]));
        $answer = $this->client()->request('post', 'custom/thing', ['json' => ['a' => 1], 'query' => ['x' => [1, 2], 'skipped' => null]]);
        self::assertSame(['ok' => true], $answer);
        self::assertSame('https://erp.example.com/api/v1/custom/thing?x=1&x=2', (string) $this->lastRequest()->getUri());
        self::assertNotSame('', $this->lastRequest()->getHeaderLine('idempotency-key'));
    }

    public function testSendsTheClientsAndTheCallsHeaders(): void
    {
        $this->reply(self::json(['data' => []]));
        $this->client(['headers' => ['X-App' => 'shop']])->health->get(['headers' => ['X-Trace' => 't1']]);
        self::assertSame('shop', $this->lastRequest()->getHeaderLine('x-app'));
        self::assertSame('t1', $this->lastRequest()->getHeaderLine('x-trace'));
    }

    public function testReportsEveryAnswer(): void
    {
        $this->reply(self::problem(503, 'server.unavailable', [], ['retry-after' => '0']), self::json(['data' => []]));
        $seen = [];
        $this->client(['onResponse' => function (ResponseInfo $info) use (&$seen): void {
            $seen[] = [$info->operation, $info->status, $info->attempt];
        }])->health->get();
        self::assertSame([['health.get', 503, 0], ['health.get', 200, 1]], $seen);
    }

    // --- idempotency ------------------------------------------------------

    public function testGivesAPostAKeyOfItsOwnKeptAcrossRetries(): void
    {
        $this->reply(self::problem(503, 'server.unavailable', [], ['retry-after' => '0']), self::json(['data' => self::INVOICE]));
        $this->client()->invoice->validate('inv1', ['version' => 3]);
        $requests = $this->requests();
        self::assertCount(2, $requests);
        $key = $requests[0]->getHeaderLine('idempotency-key');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{8,100}$/', $key);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key);
        self::assertSame($key, $requests[1]->getHeaderLine('idempotency-key'));
    }

    public function testSendsTheKeyGivenOrNoneWhenToldSo(): void
    {
        $this->reply(self::json(['data' => self::INVOICE]));
        $client = $this->client();
        $client->invoice->validate('inv1', ['version' => 3], ['idempotencyKey' => 'my-key-123']);
        $client->invoice->validate('inv1', ['version' => 3], ['idempotencyKey' => false]);
        $client->invoice->validate('inv1', ['version' => 3], ['headers' => ['idempotency-key' => 'from-header-1']]);
        $requests = $this->requests();
        self::assertSame('my-key-123', $requests[0]->getHeaderLine('idempotency-key'));
        self::assertFalse($requests[1]->hasHeader('idempotency-key'));
        self::assertSame('from-header-1', $requests[2]->getHeaderLine('idempotency-key'));
    }

    public function testAddsNoneToAPutOrAPatchUnlessGiven(): void
    {
        $this->reply(self::json(['data' => []]));
        $client = $this->client();
        $client->invoice->categories->update('inv1', ['categories' => []]);
        $client->agenda->update('e1', ['version' => 1]);
        $client->agenda->update('e1', ['version' => 1], ['idempotencyKey' => 'patch-key-1']);
        $requests = $this->requests();
        self::assertSame('PUT', $requests[0]->getMethod());
        self::assertFalse($requests[0]->hasHeader('idempotency-key'));
        self::assertSame('PATCH', $requests[1]->getMethod());
        self::assertFalse($requests[1]->hasHeader('idempotency-key'));
        self::assertSame('patch-key-1', $requests[2]->getHeaderLine('idempotency-key'));
    }

    // --- retries ----------------------------------------------------------

    public function testWaitsAsLongAsRetryAfterSaysOnA429(): void
    {
        $this->reply(
            self::problem(429, 'api.rate_limited', ['detail' => '60'], ['retry-after' => '2', 'x-ratelimit-limit' => '60', 'x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '2']),
            self::json(['data' => []], 200, ['x-ratelimit-limit' => '60', 'x-ratelimit-remaining' => '59', 'x-ratelimit-reset' => '60']),
        );
        $client = $this->client();
        $client->health->get();
        self::assertCount(2, $this->requests());
        self::assertSame([2.0], $this->waits);
        self::assertEquals(new RateLimit(60, 59, 60), $client->getRateLimit());
    }

    public function testRetriesA429EvenOnAPatch(): void
    {
        // It was refused before anything ran.
        $this->reply(self::problem(429, 'api.rate_limited', [], ['retry-after' => '0']), self::json(['data' => []]));
        $this->client()->agenda->update('e1', ['version' => 1]);
        self::assertCount(2, $this->requests());
    }

    public function testRetriesA503OnAGetWithBackoffNotOnAPatchWithoutAKey(): void
    {
        $this->reply(self::problem(503, 'server.unavailable'), self::json(['data' => []]));
        $this->client()->health->get();
        self::assertCount(2, $this->requests());
        self::assertCount(1, $this->waits);
        self::assertGreaterThanOrEqual(0.375, $this->waits[0]);
        self::assertLessThanOrEqual(0.625, $this->waits[0]);

        $this->setUp();
        $this->reply(self::problem(503, 'server.unavailable'));
        try {
            $this->client()->agenda->update('e1', ['version' => 1]);
            self::fail('no exception');
        } catch (ServerException $error) {
            self::assertSame(503, $error->status);
        }
        self::assertCount(1, $this->requests());
    }

    public function testDoublesTheBackoff(): void
    {
        $this->reply(self::problem(503, 'server.unavailable'));
        try {
            $this->client(['maxRetries' => 3])->health->get();
        } catch (ServerException) {
        }
        self::assertCount(4, $this->requests());
        foreach ([0.5, 1.0, 2.0] as $i => $base) {
            self::assertGreaterThanOrEqual($base * 0.75, $this->waits[$i]);
            self::assertLessThanOrEqual($base * 1.25, $this->waits[$i]);
        }
    }

    public function testRetriesANetworkFailureWhenTheRequestMaySentTwice(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', 'https://erp.example.com');
        $this->reply(new NetworkException('connection refused', $request), self::json(['data' => self::INVOICE]));
        $this->client()->invoice->validate('inv1', ['version' => 3], ['maxRetries' => 1]);
        self::assertCount(2, $this->requests());

        $this->setUp();
        $this->reply(new NetworkException('connection refused', $request));
        try {
            $this->client()->invoice->validate('inv1', ['version' => 3], ['idempotencyKey' => false]);
            self::fail('no exception');
        } catch (InfinovaeConnectionException $error) {
            self::assertFalse($error->timedOut);
            self::assertSame('invoice.validate', $error->operation);
            self::assertInstanceOf(NetworkException::class, $error->getPrevious());
        }
        self::assertCount(1, $this->requests());
    }

    public function testGivesUpAfterMaxRetriesAndThrowsTheLastRefusal(): void
    {
        $this->reply(self::problem(429, 'api.rate_limited', ['detail' => '60'], ['retry-after' => '0']));
        try {
            $this->client(['maxRetries' => 2])->health->get();
            self::fail('no exception');
        } catch (RateLimitException $error) {
            self::assertTrue($error->isRateLimited());
            self::assertSame(0, $error->retryAfter);
            self::assertSame('60', $error->detail);
        }
        self::assertCount(3, $this->requests());
    }

    public function testDoesNotWaitLongerThanMaxRetryAfterSeconds(): void
    {
        $this->reply(self::problem(429, 'api.rate_limited', [], ['retry-after' => '3600']));
        try {
            $this->client()->health->get();
            self::fail('no exception');
        } catch (RateLimitException $error) {
            self::assertSame(3600, $error->retryAfter);
        }
        self::assertCount(1, $this->requests());
        self::assertSame([], $this->waits);
    }

    public function testTellsATimeoutThenRetriesAGet(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('GET', 'https://erp.example.com');
        $this->reply(new NetworkException('cURL error 28: Operation timed out after 20 milliseconds', $request), self::json(['data' => []]));
        self::assertSame(['data' => []], $this->client()->health->get());
        self::assertCount(2, $this->requests());

        $this->setUp();
        $this->reply(new NetworkException('cURL error 28: Operation timed out after 10 milliseconds', $request));
        try {
            $this->client(['maxRetries' => 0])->health->get();
            self::fail('no exception');
        } catch (InfinovaeConnectionException $error) {
            self::assertTrue($error->timedOut);
            self::assertStringContainsString('timed out', $error->getMessage());
        }
    }

    public function testTheHttpClientItBuildsTimesOut(): void
    {
        // A server that accepts the connection and never answers.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
        self::assertIsResource($server, $message ?? '');
        $address = stream_socket_get_name($server, false);
        self::assertIsString($address);
        $client = new Client(baseUrl: "http://{$address}", timeout: 0.3, maxRetries: 0);
        $started = microtime(true);
        try {
            $client->health->get();
            self::fail('no exception');
        } catch (InfinovaeConnectionException $error) {
            self::assertTrue($error->timedOut, $error->getMessage());
        } finally {
            fclose($server);
        }
        self::assertLessThan(5, microtime(true) - $started);
    }

    public function testReadsRetryAfterAsSecondsOrAsADate(): void
    {
        self::assertSame(5, Client::retryAfterSeconds('5'));
        self::assertSame(2, Client::retryAfterSeconds('1.5'));
        self::assertSame(10, Client::retryAfterSeconds(gmdate('D, d M Y H:i:s', 10) . ' GMT', 0));
        self::assertNull(Client::retryAfterSeconds('soon'));
        self::assertNull(Client::retryAfterSeconds(''));
    }

    public function testRetriesAnAnswerThatIsNotTheJsonItSays(): void
    {
        $broken = new Response(200, ['content-type' => 'application/json'], '{"data": [');
        $this->reply($broken, self::json(['data' => []]));
        self::assertSame(['data' => []], $this->client()->health->get());

        $this->setUp();
        $this->reply($broken);
        $this->expectException(InfinovaeConnectionException::class);
        $this->client(['maxRetries' => 0])->health->get();
    }

    // --- errors -----------------------------------------------------------

    public function testParsesAProblemDocumentWithFieldErrors(): void
    {
        $this->reply(self::problem(400, 'request.validation_failed', [
            'errors' => [['path' => '/version', 'code' => 'required', 'message' => 'must have required property version']],
        ], ['x-request-id' => 'req-1']));
        try {
            $this->client()->invoice->validate('inv1', ['version' => 3]);
            self::fail('no exception');
        } catch (ValidationException $error) {
            self::assertSame(400, $error->status);
            self::assertSame('request.validation_failed', $error->code);
            self::assertSame('request.validation_failed', $error->getCode());
            self::assertTrue($error->isValidation());
            self::assertSame('/version', $error->errors[0]['path']);
            self::assertSame('req-1', $error->requestId);
            self::assertSame('invoice.validate', $error->operation);
            self::assertStringContainsString('400 request.validation_failed', $error->getMessage());
            self::assertIsArray($error->body);
        }
    }

    public function testTellsNotFoundConflictForbiddenAndUnauthorizedApart(): void
    {
        $cases = [
            [404, 'invoice.not_found', 'isNotFound', NotFoundException::class],
            [409, 'conflict.stale_version', 'isConflict', ConflictException::class],
            [403, 'auth.forbidden', 'isForbidden', PermissionException::class],
            [401, 'api.token_expired', 'isUnauthorized', AuthenticationException::class],
        ];
        foreach ($cases as [$status, $code, $helper, $class]) {
            $this->setUp();
            $this->reply(self::problem($status, $code, ['detail' => 'invoice:read']));
            try {
                $this->client()->invoice->get('x');
                self::fail('no exception');
            } catch (InfinovaeException $error) {
                self::assertInstanceOf($class, $error);
                self::assertSame($code, $error->code);
                self::assertTrue($error->{$helper}());
                self::assertFalse($error->isValidation());
                self::assertSame('invoice:read', $error->detail);
            }
        }
    }

    public function testCopesWithARefusalThatIsNotAProblemDocument(): void
    {
        $this->reply(new Response(502, ['content-type' => 'text/html'], '<html>Bad gateway</html>'));
        try {
            $this->client(['maxRetries' => 0])->health->get();
            self::fail('no exception');
        } catch (ServerException $error) {
            self::assertSame(502, $error->status);
            self::assertSame('http.502', $error->code);
            self::assertSame('<html>Bad gateway</html>', $error->body);
        }
    }

    // --- pagination -------------------------------------------------------

    private static function page(int $n, int $items, int $total, int $limit = 2, bool $atLeast = false): Response
    {
        $data = [];
        for ($i = 0; $i < $items; $i++) {
            $data[] = ['id' => 'i' . (($n - 1) * $limit + $i + 1)];
        }
        return self::json(['data' => $data, 'meta' => ['total' => $total, 'page' => $n, 'limit' => $limit] + ($atLeast ? ['atLeast' => true] : [])]);
    }

    public function testWalksEveryPageAndStopsAtTheTotal(): void
    {
        $this->reply(self::page(1, 2, 5), self::page(2, 2, 5), self::page(3, 1, 5));
        $ids = [];
        foreach ($this->client()->invoice->listAll(['status' => 'validated', 'limit' => 2]) as $item) {
            $ids[] = $item['id'];
        }
        self::assertSame(['i1', 'i2', 'i3', 'i4', 'i5'], $ids);
        self::assertSame(['1', '2', '3'], array_map(fn (RequestInterface $r) => self::queryOf($r)['page'], $this->requests()));
        self::assertSame('validated', self::queryOf($this->requests()[2])['status']);
    }

    public function testDoesNotAskPastAnExactTotal(): void
    {
        $this->reply(self::page(1, 2, 4), self::page(2, 2, 4));
        self::assertCount(4, $this->client()->invoice->listAll()->toArray());
        self::assertCount(2, $this->requests());
    }

    public function testGoesOnWhileTheTotalIsOnlyALowerBound(): void
    {
        $this->reply(self::page(1, 2, 2, 2, true), self::page(2, 2, 2, 2, true), self::page(3, 0, 2, 2, true));
        self::assertCount(4, $this->client()->invoice->listAll()->toArray());
        self::assertCount(3, $this->requests());
    }

    public function testFetchesNothingUntilIterated(): void
    {
        $this->reply(self::page(1, 1, 1));
        $pager = $this->client()->thirdparty->customers->listAll(['search' => 'sarl']);
        self::assertCount(0, $this->requests());
        self::assertCount(1, $pager->toArray());
        self::assertCount(1, $this->requests());
    }

    public function testRefusesToPageAListMarkedXListFalse(): void
    {
        $client = $this->client();
        foreach ([['thirdparty.customers.export.get', '/customers/export', 24], ['health.get', '/health', 0]] as [$id, $path, $flags]) {
            try {
                $client->pages($id, 'GET', $path, [], [], [], $flags);
                self::fail('no exception');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('not a paged list', $error->getMessage());
            }
        }
        self::assertFalse((new \ReflectionClass($client->thirdparty->customers->export))->hasMethod('getAll'));
    }

    // --- files ------------------------------------------------------------

    public function testSendsAnUploadAsMultipartWithFileNames(): void
    {
        $this->reply(self::json(['data' => ['id' => 'a1']], 201));
        $client = $this->client();
        $temporary = tempnam(sys_get_temp_dir(), 'inv');
        self::assertIsString($temporary);
        $path = "{$temporary}.pdf";
        file_put_contents($path, '%PDF-1.7');
        $handle = fopen('php://memory', 'r+');
        self::assertIsResource($handle);
        fwrite($handle, 'from a resource');
        rewind($handle);
        try {
            $client->invoice->attachments->create('inv1', ['file' => Upload::fromPath($path, 'scan.pdf')]);
            $client->invoice->attachments->create('inv1', ['file' => Upload::fromString('hello', 'hello.txt', 'text/plain')]);
            $client->invoice->attachments->create('inv1', ['file' => new \SplFileInfo($path)]);
            $client->invoice->attachments->create('inv1', ['file' => $handle]);
            $client->invoice->attachments->create('inv1', ['file' => \GuzzleHttp\Psr7\Utils::streamFor('a stream')]);
        } finally {
            unlink($path);
            unlink($temporary);
            fclose($handle);
        }
        $parts = [];
        foreach ($this->requests() as $request) {
            self::assertMatchesRegularExpression('#^multipart/form-data; boundary=infinovae-[0-9a-f]{24}$#', $request->getHeaderLine('content-type'));
            $parts[] = (string) $request->getBody();
        }
        self::assertStringContainsString("name=\"file\"; filename=\"scan.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7\r\n", $parts[0]);
        self::assertStringContainsString("filename=\"hello.txt\"\r\nContent-Type: text/plain\r\n\r\nhello\r\n", $parts[1]);
        self::assertStringContainsString('filename="' . basename($path) . "\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7\r\n", $parts[2]);
        self::assertStringContainsString("filename=\"file\"\r\nContent-Type: application/octet-stream\r\n\r\nfrom a resource\r\n", $parts[3]);
        self::assertStringContainsString("\r\n\r\na stream\r\n", $parts[4]);
        self::assertStringEndsWith("--\r\n", $parts[0]);
    }

    public function testSendsTheSameUploadAgainOnARetry(): void
    {
        $this->reply(self::problem(503, 'server.unavailable', [], ['retry-after' => '0']), self::json(['data' => ['id' => 'a1']], 201));
        $this->client()->invoice->attachments->create('inv1', ['file' => Upload::fromString('%PDF', 'a.pdf')]);
        [$first, $second] = $this->requests();
        self::assertSame((string) $first->getBody(), (string) $second->getBody());
        self::assertSame($first->getHeaderLine('idempotency-key'), $second->getHeaderLine('idempotency-key'));
    }

    public function testAnswersAFileWithItsNameTypeAndContent(): void
    {
        $this->reply(new Response(200, [
            'content-type' => 'application/pdf',
            'content-length' => '4',
            'content-disposition' => "attachment; filename=\"DEVIS.pdf\"; filename*=UTF-8''Devis%20%C3%A9t%C3%A9.pdf",
        ], '%PDF'));
        $file = $this->client()->quote->pdf->get('q1');
        self::assertInstanceOf(File::class, $file);
        self::assertSame('Devis été.pdf', $file->filename);
        self::assertSame('application/pdf', $file->contentType);
        self::assertSame(4, $file->size);
        self::assertSame('%PDF', $file->contents());
        self::assertSame('%PDF', $file->contents(), 'read again');
        $path = tempnam(sys_get_temp_dir(), 'inv');
        try {
            self::assertSame(4, $file->saveTo($path));
            self::assertSame('%PDF', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testAnswersACsvExportAsAFileToo(): void
    {
        $this->reply(new Response(200, ['content-type' => 'text/csv; charset=utf-8', 'content-disposition' => 'attachment; filename=export.csv'], "a;b\n1;2\n"));
        $file = $this->client()->request('GET', '/customers/export');
        self::assertInstanceOf(File::class, $file);
        self::assertSame('export.csv', $file->filename);
        self::assertSame("a;b\n1;2\n", $file->contents());
    }

    // --- the HTTP client ----------------------------------------------------

    public function testBuildsGuzzleWithItsTimeoutWhenNoHttpClientIsGiven(): void
    {
        $client = new Client(baseUrl: 'https://erp.example.com', timeout: 12.5);
        $http = (new \ReflectionProperty(Client::class, 'http'))->getValue($client);
        self::assertInstanceOf(\GuzzleHttp\Client::class, $http);
        self::assertSame(12.5, $http->getConfig('timeout'));
    }
}
