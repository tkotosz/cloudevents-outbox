<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Messenger;

use CloudEvents\V1\CloudEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;
use Tkotosz\CloudEventsOutbox\Messenger\ForwardToBroker;
use Tkotosz\CloudEventsOutbox\Tests\Support\RecordingBus;

final class ForwardToBrokerTest extends TestCase
{
    private const string TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    public function testTheEventGoesToTheBrokerTransportWithItsTypeAsTheRoutingKey(): void
    {
        $bus = new RecordingBus();
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            /** @param array<mixed> $context */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $event = new CloudEvent('id-1', 'shop', 'shop.order.placed', ['id' => 'order-1'], extensions: ['traceparent' => self::TRACEPARENT, 'correlationid' => 'abc']);

        (new ForwardToBroker($bus, 'events', $logger))(new CloudEventMessage($event));

        $sent = $bus->dispatched[0];
        $message = $sent->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        self::assertSame('id-1', $message->event->getId());
        self::assertSame(['id' => 'order-1'], $message->event->getData());
        self::assertSame(['events'], $sent->last(TransportNamesStamp::class)?->getTransportNames());
        $amqp = $sent->last(AmqpStamp::class);
        self::assertSame('shop.order.placed', $amqp?->getRoutingKey());
        self::assertSame(['content_type' => 'application/cloudevents+json', 'delivery_mode' => 2, 'message_id' => 'id-1'], $amqp->getAttributes());
        self::assertSame(['Event sent to the broker'], $logger->messages);
    }

    public function testTheTraceContinuesAndOtherExtensionsAreKept(): void
    {
        $bus = new RecordingBus();
        $event = new CloudEvent('id-1', 'shop', 'shop.order.placed', extensions: ['traceparent' => self::TRACEPARENT, 'correlationid' => 'abc']);

        (new ForwardToBroker($bus, 'events'))(new CloudEventMessage($event));

        $message = $bus->dispatched[0]->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        $extensions = $message->event->getExtensions();
        // Without an OpenTelemetry SDK the producer span is a no-op, so the trace stays the recorded one.
        self::assertSame(self::TRACEPARENT, $extensions['traceparent'] ?? null);
        self::assertSame('abc', $extensions['correlationid'] ?? null);
    }
}
