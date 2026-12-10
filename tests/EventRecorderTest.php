<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests;

use PHPUnit\Framework\TestCase;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\ExtensionProvider;
use Tkotosz\CloudEventsOutbox\Tests\Support\FixedClock;
use Tkotosz\CloudEventsOutbox\Tests\Support\ListOutbox;

final class EventRecorderTest extends TestCase
{
    public function testTheEventIsBuiltAndStoredInTheOutbox(): void
    {
        $outbox = new ListOutbox();
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-10T22:30:00.123+01:00'));
        $recorder = new EventRecorder($outbox, 'shop', clock: $clock);

        $event = $recorder->record('shop.order.placed', 'order-1', ['id' => 'order-1']);

        self::assertSame([$event], $outbox->events);
        self::assertSame('1.0', $event->getSpecVersion());
        self::assertSame('shop', $event->getSource());
        self::assertSame('shop.order.placed', $event->getType());
        self::assertSame('order-1', $event->getSubject());
        self::assertSame(['id' => 'order-1'], $event->getData());
        self::assertSame('application/json', $event->getDataContentType());
        self::assertSame('2026-12-10T21:30:00.123+00:00', $event->getTime()?->format('Y-m-d\TH:i:s.vP'));
    }

    public function testTheIdIsAUuid7CarryingTheTimeInMilliseconds(): void
    {
        $recorder = new EventRecorder(new ListOutbox(), 'shop', clock: new FixedClock(new \DateTimeImmutable('@1796938200.123')));

        $id = $recorder->record('shop.order.placed', 'order-1', [])->getId();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        self::assertSame(1796938200123, hexdec(str_replace('-', '', substr($id, 0, 13))));
    }

    public function testIdsSortByTime(): void
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-10T22:30:00.001Z'));
        $recorder = new EventRecorder(new ListOutbox(), 'shop', clock: $clock);
        $first = $recorder->record('a', 's', [])->getId();
        $clock->now = new \DateTimeImmutable('2026-12-10T22:30:00.002Z');
        $second = $recorder->record('a', 's', [])->getId();

        self::assertLessThan(0, strcmp($first, $second));
    }

    public function testExtensionsComeFromTheProvidersWithoutNullsTheFirstProviderWinning(): void
    {
        $recorder = new EventRecorder(new ListOutbox(), 'shop', [
            self::provider(['correlationid' => 'abc', 'traceparent' => null]),
            self::provider(['correlationid' => 'ignored', 'tenant' => 'one']),
        ]);

        $event = $recorder->record('shop.order.placed', 'order-1', []);

        self::assertSame(['correlationid' => 'abc', 'tenant' => 'one'], $event->getExtensions());
    }

    /** @param array<string, bool|int|string|null> $values */
    private static function provider(array $values): ExtensionProvider
    {
        return new class ($values) implements ExtensionProvider {
            /** @param array<string, bool|int|string|null> $values */
            public function __construct(private readonly array $values)
            {
            }

            public function extensions(): array
            {
                return $this->values;
            }
        };
    }
}
