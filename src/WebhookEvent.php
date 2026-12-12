<?php

declare(strict_types=1);

namespace Infinovae;

/**
 * A verified webhook delivery.
 *
 * @phpstan-type WebhookPayload array{
 *     id: string,
 *     event: string,
 *     entity: string,
 *     occurredAt: string,
 *     actor: string,
 *     data: array<string, mixed>,
 *     record: array<string, mixed>|null,
 * }
 */
final class WebhookEvent
{
    /**
     * @param WebhookPayload $payload
     */
    public function __construct(
        /** `x-infinovae-event`, as `invoice.validated`. */
        public readonly string $event,
        /** `x-infinovae-delivery`: keep the ones processed, and do not process one twice. */
        public readonly string $delivery,
        /** `x-infinovae-timestamp`, in seconds since the epoch. */
        public readonly int $timestamp,
        /**
         * The body: `id` (the delivery), `event`, `entity` (where it happened),
         * `occurredAt` (ISO 8601, UTC), `actor` (the account, empty for a
         * scheduled task), `data` (what the event says of itself) and `record`
         * (the record concerned, read with the webhook owner's rights, or null).
         *
         * @var WebhookPayload
         */
        public readonly array $payload,
    ) {
    }

    /**
     * What the event says of itself.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->payload['data'];
    }

    /**
     * The record concerned, or null.
     *
     * @return array<string, mixed>|null
     */
    public function record(): ?array
    {
        return $this->payload['record'];
    }
}
