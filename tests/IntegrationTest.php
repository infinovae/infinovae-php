<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use Infinovae\Client;
use Infinovae\Exception\NotFoundException;

/**
 * Against a running Infinovae, read-only: set INFINOVAE_URL and
 * INFINOVAE_TOKEN (a read-only token of a test installation). Skipped
 * otherwise. Nothing is created, changed or deleted.
 */
final class IntegrationTest extends \PHPUnit\Framework\TestCase
{
    private Client $client;

    protected function setUp(): void
    {
        $url = getenv('INFINOVAE_URL');
        $token = getenv('INFINOVAE_TOKEN');
        if (!$url || !$token) {
            self::markTestSkipped('set INFINOVAE_URL and INFINOVAE_TOKEN (read-only) to run against an installation');
        }
        $this->client = new Client(baseUrl: $url, token: $token);
    }

    public function testAnswersTheHealthCheck(): void
    {
        self::assertSame('ok', $this->client->health->get()['status']);
    }

    public function testListsCustomersAndTellsTheTokenRate(): void
    {
        $page = $this->client->thirdparty->customers->list(['limit' => 5]);
        self::assertLessThanOrEqual(5, count($page['data']));
        self::assertSame(1, $page['meta']['page']);
        self::assertGreaterThan(0, $this->client->getRateLimit()?->limit);
    }

    public function testPagesThroughInvoices(): void
    {
        $seen = 0;
        foreach ($this->client->invoice->listAll(['limit' => 2]) as $invoice) {
            self::assertNotSame('', $invoice['id']);
            if (++$seen >= 5) {
                break;
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testRefusesAnUnknownRecordWithAProblemDocument(): void
    {
        try {
            $this->client->invoice->get('000000000000000000000000');
            self::fail('no exception');
        } catch (NotFoundException $error) {
            self::assertTrue($error->isNotFound());
            self::assertMatchesRegularExpression('/not_found$/', $error->code);
        }
    }
}
