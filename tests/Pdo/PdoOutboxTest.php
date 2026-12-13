<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Pdo;

use CloudEvents\V1\CloudEvent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Pdo\OutboxRelay;
use Tkotosz\CloudEventsOutbox\Pdo\PdoOutbox;
use Tkotosz\CloudEventsOutbox\Pdo\RecordedOutsideTransaction;
use Tkotosz\CloudEventsOutbox\Tests\Support\FixedClock;
use Tkotosz\CloudEventsOutbox\Tests\Support\ListPublisher;
use Tkotosz\CloudEventsOutbox\Tests\Support\Sqlite;

/** Events stored with the change, in its transaction, then sent by the relay, oldest first. */
final class PdoOutboxTest extends TestCase
{
    public function testAnEventIsStoredWithTheChangeAndSentByTheRelay(): void
    {
        $pdo = Sqlite::database();
        $clock = new FixedClock(new DateTimeImmutable('2026-12-13T21:00:00.250+01:00'));
        $recorder = new EventRecorder(new PdoOutbox($pdo), 'shop', clock: $clock);

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO things (id) VALUES ('t1')");
        $first = $recorder->record('shop.thing.created', 't1', ['id' => 't1']);
        $pdo->commit();
        $clock->now = $clock->now->modify('+1 second');
        $pdo->beginTransaction();
        $second = $recorder->record('shop.thing.updated', 't1', ['id' => 't1']);
        $pdo->commit();

        $relay = new OutboxRelay($pdo, $publisher = new ListPublisher());
        self::assertSame(2, $relay->pending());
        self::assertSame(2, $relay->relay(100));
        self::assertSame(
            [$first->getId(), $second->getId()],
            array_map(static fn ($e) => $e->getId(), $publisher->events),
        );
        self::assertSame(['id' => 't1'], $publisher->events[0]->getData());
        // cloudevents/sdk-php writes the time to the second
        self::assertSame('2026-12-13T20:00:00', $publisher->events[0]->getTime()?->format('Y-m-d\TH:i:s'));
        self::assertSame(0, $relay->pending());
        self::assertSame(0, $relay->relay(100));
    }

    public function testAChangeRolledBackTakesItsEventWithIt(): void
    {
        $pdo = Sqlite::database();
        $recorder = new EventRecorder(new PdoOutbox($pdo), 'shop');

        $pdo->beginTransaction();
        $recorder->record('shop.thing.created', 't1', ['id' => 't1']);
        $pdo->rollBack();

        self::assertSame(0, new OutboxRelay($pdo, new ListPublisher())->pending());
    }

    public function testAnEventRecordedOutsideATransactionIsRefused(): void
    {
        $recorder = new EventRecorder(new PdoOutbox(Sqlite::database()), 'shop');

        $this->expectException(RecordedOutsideTransaction::class);
        $this->expectExceptionMessageIsOrContains(
            'The event "shop.thing.created" was recorded outside a database transaction; '
            . 'record it inside the transaction of the change it describes.',
        );
        $recorder->record('shop.thing.created', 't1', []);
    }

    public function testAnEventTheBrokerRefusesStaysStoredWithTheOnesAfterIt(): void
    {
        $pdo = Sqlite::database();
        $clock = new FixedClock(new DateTimeImmutable('2026-12-13T21:00:00Z'));
        $recorder = new EventRecorder(new PdoOutbox($pdo), 'shop', clock: $clock);
        $pdo->beginTransaction();
        foreach (['created', 'refused', 'deleted'] as $i => $what) {
            $clock->now = $clock->now->modify("+$i seconds");
            $recorder->record("shop.thing.$what", 't1', []);
        }
        $pdo->commit();
        $relay = new OutboxRelay($pdo, $publisher = new ListPublisher('shop.thing.refused'));

        try {
            $relay->relay(100);
            self::fail('The refused event was sent');
        } catch (RuntimeException) {
        }

        self::assertSame(['shop.thing.created'], array_map(static fn ($e) => $e->getType(), $publisher->events));
        self::assertSame(2, $relay->pending());
    }

    public function testAnEventWithoutATimeIsStoredAsRecordedNow(): void
    {
        $pdo = Sqlite::database();
        $pdo->beginTransaction();
        new PdoOutbox($pdo)->store(new CloudEvent('e1', 'shop', 'shop.thing.created'));
        $pdo->commit();

        $recorded = $pdo->query('SELECT recorded_at FROM outbox');
        self::assertNotFalse($recorded);
        $at = $recorded->fetchColumn();
        self::assertIsString($at);
        self::assertSame(gmdate('Y-m-d\TH'), substr($at, 0, 13));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $at);
    }

    public function testTheRelaySendsAtMostTheLimit(): void
    {
        $pdo = Sqlite::database();
        $recorder = new EventRecorder(new PdoOutbox($pdo), 'shop');
        $pdo->beginTransaction();
        foreach (range(1, 3) as $n) {
            $recorder->record('shop.thing.created', "t$n", []);
        }
        $pdo->commit();
        $relay = new OutboxRelay($pdo, new ListPublisher());

        self::assertSame(2, $relay->relay(2));
        self::assertSame(1, $relay->pending());
    }
}
