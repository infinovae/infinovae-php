<?php

/**
 * Receives Infinovae's webhook deliveries in Symfony: a controller.
 *
 *   composer require infinovae/infinovae-php
 *   # .env.local: INFINOVAE_WEBHOOK_SECRET=…
 *   # config/services.yaml: App\Controller\InfinovaeWebhookController: { arguments: { $secret: '%env(INFINOVAE_WEBHOOK_SECRET)%' } }
 */

declare(strict_types=1);

namespace App\Controller;

use Infinovae\Exception\WebhookVerificationException;
use Infinovae\Webhook;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class InfinovaeWebhookController
{
    public function __construct(
        private readonly string $secret,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/infinovae/webhook', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        try {
            // getContent(): the raw body, byte for byte.
            $event = Webhook::verify($request->getContent(), $request->headers->all(), $this->secret);
        } catch (WebhookVerificationException) {
            return new Response(status: 401);
        }

        // The same delivery may come twice: process it once.
        $seen = $this->cache->getItem('infinovae-delivery-' . preg_replace('/\W/', '', $event->delivery));
        if (!$seen->isHit()) {
            $this->cache->save($seen->set(true)->expiresAfter(3 * 86400));
            // A Messenger message, to answer fast: $bus->dispatch(new InfinovaeEvent($event->event, $event->payload));
            $this->logger->info("Infinovae {$event->event}", $event->data());
        }

        return new Response(status: 200);
    }
}
