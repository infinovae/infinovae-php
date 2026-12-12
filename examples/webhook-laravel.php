<?php

/**
 * Receives Infinovae's webhook deliveries in Laravel: a route for
 * routes/api.php (no CSRF there; in routes/web.php, exclude the path from
 * the CSRF check).
 *
 *   composer require infinovae/infinovae-php
 *   # .env: INFINOVAE_WEBHOOK_SECRET=…  (config/services.php: 'infinovae' => ['webhook_secret' => env('INFINOVAE_WEBHOOK_SECRET')])
 */

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Infinovae\Exception\WebhookVerificationException;
use Infinovae\Webhook;

Route::post('/infinovae/webhook', function (Request $request) {
    try {
        // getContent(): the raw body, not $request->all(), which is decoded JSON.
        $event = Webhook::verify($request->getContent(), $request->headers->all(), config('services.infinovae.webhook_secret'));
    } catch (WebhookVerificationException) {
        return response()->noContent(401);
    }

    // The same delivery may come twice: process it once.
    if (Cache::add("infinovae-delivery:{$event->delivery}", true, now()->addDays(3))) {
        // A queued job, to answer fast: \App\Jobs\HandleInfinovaeEvent::dispatch($event->event, $event->payload);
        logger()->info("Infinovae {$event->event}", $event->data());
    }

    return response()->noContent(200);
});
