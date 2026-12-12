<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Messenger;

use CloudEvents\V1\CloudEvent;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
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
            /** @var list<array{string, array<mixed>}> */
            public array $messages = [];

            /** @param array<mixed> $context */
            public function log($level, Stringable|string $message, array $context = []): void
            {
                $this->messages[] = [(string) $message, $context];
            }
        };
        $event = new CloudEvent(
            'id-1',
            'shop',
            'shop.order.placed',
            ['id' => 'order-1'],
            extensions: ['traceparent' => self::TRACEPARENT, 'correlationid' => 'abc'],
        );

        (new ForwardToBroker($bus, 'events', $logger))(new CloudEventMessage($event));

        $sent = $bus->dispatched[0];
        $message = $sent->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        self::assertSame('id-1', $message->event->getId());
        self::assertSame(['id' => 'order-1'], $message->event->getData());
        self::assertSame(['events'], $sent->last(TransportNamesStamp::class)?->getTransportNames());
        $amqp = $sent->last(AmqpStamp::class);
        self::assertSame('shop.order.placed', $amqp?->getRoutingKey());
        self::assertSame(0, $amqp->getFlags());
        self::assertSame(
            ['content_type' => 'application/cloudevents+json', 'delivery_mode' => 2, 'message_id' => 'id-1'],
            $amqp->getAttributes(),
        );
        self::assertSame(
            [['Event sent to the broker', ['type' => 'shop.order.placed', 'eventId' => 'id-1']]],
            $logger->messages,
        );
    }

    public function testTheTraceContinuesAndOtherExtensionsAreKept(): void
    {
        $bus = new RecordingBus();
        $event = new CloudEvent(
            'id-1',
            'shop',
            'shop.order.placed',
            extensions: ['traceparent' => self::TRACEPARENT, 'correlationid' => 'abc'],
        );

        (new ForwardToBroker($bus, 'events'))(new CloudEventMessage($event));

        $message = $bus->dispatched[0]->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        $extensions = $message->event->getExtensions();
        // Without an OpenTelemetry SDK the producer span is a no-op, so the trace stays the recorded one.
        self::assertSame(self::TRACEPARENT, $extensions['traceparent'] ?? null);
        self::assertSame('abc', $extensions['correlationid'] ?? null);
    }

    public function testWithAnSdkTheSentEventCarriesTheProducerSpanAChildOfTheRecordedTrace(): void
    {
        $bus = new RecordingBus();
        $spans = new InMemoryExporter();
        $event = new CloudEvent(
            'id-1',
            'shop',
            'shop.order.placed',
            extensions: ['traceparent' => self::TRACEPARENT, 'tracestate' => 'vendor=value'],
        );

        (new ForwardToBroker(
            $bus,
            'events',
            tracerProvider: new TracerProvider(new SimpleSpanProcessor($spans)),
        ))(new CloudEventMessage($event));

        self::assertFalse(
            Span::getCurrent()->getContext()->isValid(),
            'The producer span is no longer the active one.',
        );
        $span = $spans->getSpans()[0] ?? null;
        self::assertInstanceOf(SpanDataInterface::class, $span);
        self::assertSame('publish shop.order.placed', $span->getName());
        self::assertSame(SpanKind::KIND_PRODUCER, $span->getKind());
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $span->getTraceId());
        self::assertSame('b7ad6b7169203331', $span->getParentSpanId());
        self::assertSame(
            ['messaging.destination.name' => 'events', 'messaging.message.id' => 'id-1'],
            $span->getAttributes()->toArray(),
        );
        $message = $bus->dispatched[0]->getMessage();
        self::assertInstanceOf(CloudEventMessage::class, $message);
        self::assertSame(
            [
                'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-' . $span->getSpanId() . '-01',
                'tracestate' => 'vendor=value',
            ],
            $message->event->getExtensions(),
        );
    }

    public function testAFailedSendMarksTheSpanAsAnError(): void
    {
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new RuntimeException('The broker is down.');
            }
        };
        $spans = new InMemoryExporter();
        $forward = new ForwardToBroker(
            $bus,
            'events',
            tracerProvider: new TracerProvider(new SimpleSpanProcessor($spans)),
        );

        try {
            $forward(new CloudEventMessage(new CloudEvent('id-1', 'shop', 'shop.order.placed')));
            self::fail('Expected the exception of the bus.');
        } catch (RuntimeException $e) {
            self::assertSame('The broker is down.', $e->getMessage());
        }

        $span = $spans->getSpans()[0] ?? null;
        self::assertInstanceOf(SpanDataInterface::class, $span);
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('The broker is down.', $span->getStatus()->getDescription());
        self::assertSame('exception', ($span->getEvents()[0] ?? null)?->getName());
    }
}
