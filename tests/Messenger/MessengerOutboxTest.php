<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Messenger;

use CloudEvents\V1\CloudEvent;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;
use Tkotosz\CloudEventsOutbox\Messenger\MessengerOutbox;
use Tkotosz\CloudEventsOutbox\Messenger\RecordedOutsideTransaction;
use Tkotosz\CloudEventsOutbox\Tests\Support\RecordingBus;

final class MessengerOutboxTest extends TestCase
{
    private static function event(): CloudEvent
    {
        return new CloudEvent('id-1', 'shop', 'shop.order.placed');
    }

    public function testTheEventIsDispatchedAsACloudEventMessage(): void
    {
        $bus = new RecordingBus();
        $event = self::event();

        (new MessengerOutbox($bus))->store($event);

        $message = $bus->dispatched[0]->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        self::assertSame($event, $message->event);
    }

    public function testGivenTheConnectionItRefusesEventsOutsideATransaction(): void
    {
        $bus = new RecordingBus();
        $outbox = new MessengerOutbox($bus, DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        try {
            $outbox->store(self::event());
            self::fail('Expected RecordedOutsideTransaction.');
        } catch (RecordedOutsideTransaction $e) {
            self::assertStringContainsString(
                '"shop.order.placed" was recorded outside a database transaction',
                $e->getMessage(),
            );
        }
        self::assertSame([], $bus->dispatched);
    }

    public function testGivenTheConnectionItAcceptsEventsInsideATransaction(): void
    {
        $bus = new RecordingBus();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $outbox = new MessengerOutbox($bus, $connection);

        $connection->transactional(static fn () => $outbox->store(self::event()));

        self::assertCount(1, $bus->dispatched);
    }
}
