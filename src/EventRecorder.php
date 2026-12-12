<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

use CloudEvents\V1\CloudEvent;
use CloudEvents\V1\CloudEventInterface;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * Records CloudEvents: builds the event and stores it in the outbox. Call it inside the
 * transaction of the change the event describes.
 *
 * Every event gets a UUIDv7 id (time-ordered), the recorder's source, the current time in UTC,
 * JSON data, and the extension attributes of the extension providers.
 */
final class EventRecorder
{
    /** @param iterable<ExtensionProvider> $extensionProviders */
    public function __construct(
        private readonly Outbox $outbox,
        private readonly string $source,
        private readonly iterable $extensionProviders = [],
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    /**
     * @param string $type what happened, for example `shop.order.placed`
     * @param string $subject what it happened to, usually the entity's id
     * @param array<mixed> $data the event's JSON data; a thin payload (ids and key fields) keeps
     *        consumers from depending on more than they need
     */
    public function record(string $type, string $subject, array $data): CloudEventInterface
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $extensions = [];
        foreach ($this->extensionProviders as $provider) {
            $extensions += array_filter(
                $provider->extensions(),
                static fn (bool|int|string|null $value): bool => $value !== null,
            );
        }

        $event = new CloudEvent(
            id: self::uuid7($now),
            source: $this->source,
            type: $type,
            data: $data,
            dataContentType: 'application/json',
            subject: $subject,
            time: $now,
            extensions: $extensions,
        );
        $this->outbox->store($event);

        return $event;
    }

    /** A UUID version 7 (RFC 9562): the Unix time in milliseconds, then random bits. */
    private static function uuid7(DateTimeImmutable $now): string
    {
        $milliseconds = intdiv((int) $now->format('Uu'), 1000);
        // The 48-bit time: the low 6 bytes of the 64-bit big-endian number.
        $bytes = substr(pack('J', $milliseconds), 2) . random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70); // version 7
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // RFC 9562 variant
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20),
        );
    }
}
