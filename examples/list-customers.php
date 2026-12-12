<?php

/**
 * Lists customers: one page, then every one.
 *
 *   INFINOVAE_URL=https://erp.example.com INFINOVAE_TOKEN=inv_… php examples/list-customers.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Infinovae\Client;

$infinovae = new Client(baseUrl: (string) getenv('INFINOVAE_URL'), token: (string) getenv('INFINOVAE_TOKEN'));

// One page: `data` and `meta` (total, page, limit).
$page = $infinovae->thirdparty->customers->list(['limit' => 20, 'sort' => 'name']);
echo "{$page['meta']['total']} customers; the first " . count($page['data']) . ":\n";
foreach ($page['data'] as $customer) {
    echo "- {$customer['name']}\n";
}

// Every customer, page after page, fetched as the loop goes.
$count = 0;
foreach ($infinovae->thirdparty->customers->listAll(['search' => 'sarl']) as $customer) {
    echo $customer['name'], "\n";
    $count++;
}
echo "{$count} matching \"sarl\"\n";

$rate = $infinovae->getRateLimit();
if ($rate) {
    echo "rate: {$rate->remaining} of {$rate->limit} calls left this minute\n";
}
