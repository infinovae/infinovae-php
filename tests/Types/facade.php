<?php

declare(strict_types=1);

// Type-level tests of the generated facade, read by tests/TypesTest.php
// (PHPStan's type inference): what PHPStan, Psalm and the IDEs see.

use Infinovae\Client;
use Infinovae\File;

use function PHPStan\Testing\assertType;

function types(Client $client): void
{
    assertType('Infinovae\Generated\InvoiceApi', $client->invoice);
    assertType('Infinovae\Generated\Invoice\LinesApi', $client->invoice->lines);

    $page = $client->invoice->list(['status' => 'validated']);
    assertType('int', $page['meta']['total']);
    assertType('string', $page['data'][0]['ref']);

    $customer = $client->thirdparty->customers->get('c1');
    assertType('string', $customer['data']['name']);
    assertType('bool', $customer['data']['isCustomer']);

    $trashed = $client->invoice->attachments->delete('inv1', 'a1');
    assertType('bool', $trashed['data']['trashed']);
    assertType('string|null', $trashed['data']['purgeAt']);

    foreach ($client->thirdparty->customers->listAll(['search' => 'sarl']) as $customer) {
        assertType('string', $customer['name']);
        assertType("'company'|'person'", $customer['type']);
    }

    assertType(File::class, $client->invoice->pdf->get('inv1'));
    assertType('mixed', $client->request('GET', '/anything'));
}
