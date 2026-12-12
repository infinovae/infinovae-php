<?php

/**
 * Receives Infinovae's webhook deliveries in plain PHP (any web server with
 * PHP-FPM, or `php -S`).
 *
 *   INFINOVAE_WEBHOOK_SECRET=… php -S 127.0.0.1:8080 examples/webhook-plain.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Infinovae\Exception\WebhookVerificationException;
use Infinovae\Webhook;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

try {
    // The raw body, byte for byte: the signature is on these exact bytes. The
    // headers from $_SERVER (HTTP_X_INFINOVAE_SIGNATURE…), or getallheaders().
    $event = Webhook::verify((string) file_get_contents('php://input'), $_SERVER, (string) getenv('INFINOVAE_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $error) {
    http_response_code(401);
    exit;
}

// Answer fast: anything long is done after the answer (a queue, or below
// once the answer is sent).
http_response_code(200);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// The same delivery may come twice (a lost answer): keep the ones processed a
// few days, in a database in real life.
$seen = sys_get_temp_dir() . '/infinovae-delivery-' . preg_replace('/\W/', '', $event->delivery);
if (file_exists($seen)) {
    exit;
}
touch($seen);

error_log("{$event->event} in entity {$event->payload['entity']}: " . json_encode($event->data()));
