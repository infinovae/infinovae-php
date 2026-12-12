<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use GuzzleHttp\Psr7\ServerRequest;
use Infinovae\Exception\InvalidArgumentException;
use Infinovae\Exception\WebhookVerificationException;
use Infinovae\Webhook;

final class WebhookTest extends \PHPUnit\Framework\TestCase
{
    private const SECRET = 'whsec_test_8f2c';
    private const TIMESTAMP = '1797069600';
    private const BODY = '{"id":"6759a1b2c3d4e5f601234567","event":"invoice.validated","entity":"65f000000000000000000001","occurredAt":"2026-12-12T10:00:00.000Z","actor":"65f0000000000000000000aa","data":{"id":"inv1","ref":"FA2612-0001"},"record":{"id":"inv1","ref":"FA2612-0001","total":12000}}';
    /**
     * Computed by Node.js exactly as Infinovae's `webhook.send.ts` signs:
     * `v1=` + createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex').
     */
    private const SIGNATURE = 'v1=ffb9e2934c237f0646b17d1022c12116f01c164e22d662b8aa36b61a1080024f';
    private const NOW = 1797069610;

    /** @return array<string, string> */
    private static function headers(): array
    {
        return [
            'content-type' => 'application/json',
            'x-infinovae-event' => 'invoice.validated',
            'x-infinovae-delivery' => '6759a1b2c3d4e5f601234567',
            'x-infinovae-timestamp' => self::TIMESTAMP,
            'x-infinovae-signature' => self::SIGNATURE,
        ];
    }

    /**
     * @param array<mixed> $headers
     */
    private static function refused(string $body, array $headers, string $secret = self::SECRET, int $now = self::NOW): string
    {
        try {
            Webhook::verify($body, $headers, $secret, 300, $now);
        } catch (WebhookVerificationException $error) {
            return $error->code;
        }
        self::fail('accepted');
    }

    public function testAcceptsADeliverySignedAsInfinovaeSignsIt(): void
    {
        $event = Webhook::verify(self::BODY, self::headers(), self::SECRET, now: self::NOW);
        self::assertSame('invoice.validated', $event->event);
        self::assertSame('6759a1b2c3d4e5f601234567', $event->delivery);
        self::assertSame((int) self::TIMESTAMP, $event->timestamp);
        self::assertSame(['id' => 'inv1', 'ref' => 'FA2612-0001'], $event->data());
        self::assertSame(12000, $event->record()['total'] ?? null);
        self::assertSame('65f000000000000000000001', $event->payload['entity']);
        self::assertSame('2026-12-12T10:00:00.000Z', $event->payload['occurredAt']);
    }

    public function testTakesHeadersInAnyCaseListsAndServerVariables(): void
    {
        $shouting = [];
        foreach (self::headers() as $name => $value) {
            $shouting[strtoupper($name)] = [$value];
        }
        self::assertSame('invoice.validated', Webhook::verify(self::BODY, $shouting, self::SECRET, now: self::NOW)->event);
        $server = [];
        foreach (self::headers() as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        self::assertSame('invoice.validated', Webhook::verify(self::BODY, $server, self::SECRET, now: self::NOW)->event);
        $request = new ServerRequest('POST', 'https://shop.example.com/infinovae', self::headers(), self::BODY);
        self::assertSame('invoice.validated', Webhook::verifyRequest($request, self::SECRET, now: self::NOW)->event);
    }

    public function testMatchesTheSignatureSignMakes(): void
    {
        self::assertSame(self::SIGNATURE, Webhook::sign(self::SECRET, self::TIMESTAMP, self::BODY));
        self::assertSame(self::SIGNATURE, Webhook::sign(self::SECRET, (int) self::TIMESTAMP, self::BODY));
    }

    public function testTakesANonAsciiBodyByteForByte(): void
    {
        $accented = '{"id":"d1","event":"customer.created","data":{"name":"Société Générale — Été"}}';
        // Node.js, as above.
        $signature = 'v1=6a499b5446503bef252468588c52e18e4b1a0baf1a5d8ac86499dddecf993d51';
        $event = Webhook::verify($accented, ['x-infinovae-signature' => $signature] + self::headers(), self::SECRET, now: self::NOW);
        self::assertSame(['name' => 'Société Générale — Été'], $event->data());
        self::assertNull($event->record());
        // Headers first, the body's own values otherwise.
        $bare = ['x-infinovae-timestamp' => self::TIMESTAMP, 'x-infinovae-signature' => $signature];
        $event = Webhook::verify($accented, $bare, self::SECRET, now: self::NOW);
        self::assertSame('customer.created', $event->event);
        self::assertSame('d1', $event->delivery);
    }

    public function testRefusesADeliveryOutsideTheTolerance(): void
    {
        self::assertSame('timestamp_out_of_tolerance', self::refused(self::BODY, self::headers(), now: (int) self::TIMESTAMP + 301));
        self::assertSame('timestamp_out_of_tolerance', self::refused(self::BODY, self::headers(), now: (int) self::TIMESTAMP - 301));
        Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, (int) self::TIMESTAMP + 300);
        Webhook::verify(self::BODY, self::headers(), self::SECRET, 3600, (int) self::TIMESTAMP + 3000);
        $this->addToAssertionCount(2);
    }

    public function testRefusesATamperedBodyAWrongSecretAReplayedSignatureWithANewTimestamp(): void
    {
        self::assertSame('bad_signature', self::refused(str_replace('12000', '1', self::BODY), self::headers()));
        self::assertSame('bad_signature', self::refused(self::BODY, self::headers(), 'another'));
        self::assertSame('bad_signature', self::refused(self::BODY, ['x-infinovae-timestamp' => (string) self::NOW] + self::headers()));
        $flipped = substr(self::SIGNATURE, 0, -1) . (str_ends_with(self::SIGNATURE, '0') ? '1' : '0');
        self::assertSame('bad_signature', self::refused(self::BODY, ['x-infinovae-signature' => $flipped] + self::headers()));
        self::assertSame('bad_signature', self::refused(self::BODY, ['x-infinovae-signature' => substr(self::SIGNATURE, 3)] + self::headers()));
        self::assertSame('bad_signature', self::refused(self::BODY, ['x-infinovae-signature' => 'v0=' . substr(self::SIGNATURE, 3)] + self::headers()));
        // Several signatures: one valid is enough.
        Webhook::verify(self::BODY, ['x-infinovae-signature' => 'v2=abc, ' . self::SIGNATURE] + self::headers(), self::SECRET, now: self::NOW);
        // In capitals: still the same hex.
        Webhook::verify(self::BODY, ['x-infinovae-signature' => 'v1=' . strtoupper(substr(self::SIGNATURE, 3))] + self::headers(), self::SECRET, now: self::NOW);
    }

    public function testRefusesMissingOrMalformedHeadersAndABodyThatIsNotJson(): void
    {
        $unsigned = self::headers();
        unset($unsigned['x-infinovae-signature']);
        self::assertSame('missing_header', self::refused(self::BODY, $unsigned));
        self::assertSame('missing_header', self::refused(self::BODY, ['x-infinovae-signature' => []] + self::headers()));
        self::assertSame('bad_timestamp', self::refused(self::BODY, ['x-infinovae-timestamp' => '12a'] + self::headers()));
        $text = 'not json';
        self::assertSame('bad_payload', self::refused($text, ['x-infinovae-signature' => Webhook::sign(self::SECRET, self::TIMESTAMP, $text)] + self::headers()));
        self::assertSame('bad_payload', self::refused('"a string"', ['x-infinovae-signature' => Webhook::sign(self::SECRET, self::TIMESTAMP, '"a string"')] + self::headers()));
        $this->expectException(InvalidArgumentException::class);
        Webhook::verify(self::BODY, self::headers(), '', now: self::NOW);
    }

    public function testComparesInConstantTime(): void
    {
        // hash_equals, not ===: checked in the source, as timing cannot be measured reliably here.
        $source = (string) file_get_contents(__DIR__ . '/../src/Webhook.php');
        self::assertStringContainsString('hash_equals($expected, strtolower($pieces[1]))', $source);
    }
}
