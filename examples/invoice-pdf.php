<?php

/**
 * Creates an invoice, issues it (validation gives it its number) and saves its PDF.
 *
 *   INFINOVAE_URL=https://erp.example.com INFINOVAE_TOKEN=inv_… CUSTOMER_ID=… php examples/invoice-pdf.php
 *
 * Writes to the installation, and a validated invoice cannot be deleted: use a test one.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Infinovae\Client;
use Infinovae\Scale;

use function Infinovae\toMinor;

$infinovae = new Client(baseUrl: (string) getenv('INFINOVAE_URL'), token: (string) getenv('INFINOVAE_TOKEN'));

$draft = $infinovae->invoice->create([
    'customer' => (string) getenv('CUSTOMER_ID'),
    'lines' => [
        [
            'kind' => 'item',
            'label' => 'Maintenance, December',
            'quantity' => toMinor('1', Scale::QUANTITY),
            'unitPrice' => toMinor('120', Scale::UNIT_PRICE),
            'vatRate' => 'FR-2000',
        ],
    ],
])['data'];

$invoice = $infinovae->invoice->validate($draft['id'], ['version' => $draft['version']])['data'];
echo "invoice {$invoice['ref']} issued\n";

// A file: its name from Content-Disposition, its body written chunk by chunk.
$pdf = $infinovae->invoice->pdf->get($invoice['id']);
// The name comes from the server: never use it as a path as it is.
$name = basename($pdf->filename ?? "{$invoice['ref']}.pdf");
$bytes = $pdf->saveTo(__DIR__ . "/{$name}");
echo "saved {$name} ({$pdf->contentType}, {$bytes} bytes)\n";
