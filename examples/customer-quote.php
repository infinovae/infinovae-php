<?php

/**
 * Creates a customer, then a quote for it with one line, and validates it.
 *
 *   INFINOVAE_URL=https://erp.example.com INFINOVAE_TOKEN=inv_… php examples/customer-quote.php
 *
 * Writes to the installation: use a test one.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Infinovae\Client;
use Infinovae\Exception\ConflictException;
use Infinovae\Exception\InfinovaeException;
use Infinovae\Money;
use Infinovae\Scale;

use function Infinovae\toMinor;

$infinovae = new Client(baseUrl: (string) getenv('INFINOVAE_URL'), token: (string) getenv('INFINOVAE_TOKEN'));

try {
    // Every POST carries an Idempotency-Key of its own: retried after a lost
    // answer, it is not created twice.
    $customer = $infinovae->thirdparty->customers->create([
        'name' => 'Atelier Dupont',
        'type' => 'company',
        'isCustomer' => true,
        'emails' => ['contact@atelier-dupont.example'],
    ])['data'];

    $quote = $infinovae->quote->create([
        'customer' => $customer['id'],
        'lines' => [
            [
                'kind' => 'item',
                'label' => 'Website design',
                // Quantities at scale 3, unit prices at scale 5: integers, never floats.
                'quantity' => toMinor('2', Scale::QUANTITY),
                'unitPrice' => toMinor('450.00', Scale::UNIT_PRICE),
                'vatRate' => 'FR-2000',
            ],
        ],
    ])['data'];
    echo "quote {$quote['ref']} created\n";

    // Validation needs the version read, so a change made meanwhile is not overwritten.
    $validated = $infinovae->quote->validate($quote['id'], ['version' => $quote['version']])['data'];
    echo "quote {$validated['ref']} is {$validated['status']}\n";
    // Amounts at scale 2, in minor units: 108000 is 1,080.00.
    $gross = Money::fromMinor($validated['totals']['gross'], Scale::AMOUNT);
    echo 'total incl. tax: ', class_exists(NumberFormatter::class) ? $gross->format('fr-FR', $validated['currency']) : (string) $gross, "\n";
} catch (ConflictException $error) {
    fwrite(STDERR, "the record changed meanwhile, or is in the wrong state: {$error->code}\n");
    exit(1);
} catch (InfinovaeException $error) {
    fwrite(STDERR, "refused: {$error->status} {$error->code} " . ($error->detail ?? '') . "\n");
    foreach ($error->errors as $field) {
        fwrite(STDERR, "  {$field['path']}: {$field['code']}\n");
    }
    exit(1);
}
