<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\V1\CloudEventImmutable;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Message handler for the worker: takes each event from the outbox and sends it to the
 * broker's transport (an AMQP transport, for example a RabbitMQ topic exchange), with the
 * event type as the routing key.
 *
 * It sends inside a "publish <type>" producer span that continues the trace of the change
 * that recorded the event, and the sent event carries that span as its `traceparent`, so a
 * consumer's work joins the same trace. Without an OpenTelemetry SDK the span is a no-op.
 *
 * Register it as the handler of CloudEventMessage for the outbox transport only, so the
 * events it sends are not handled again.
 */
final class ForwardToBroker
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly string $brokerTransport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(CloudEventMessage $message): void
    {
        $event = $message->event;
        $recorded = $event->getExtension('traceparent');
        $parent = TraceContextPropagator::getInstance()->extract(is_string($recorded) ? ['traceparent' => $recorded] : []);
        $span = Globals::tracerProvider()->getTracer('tkotosz/cloudevents-outbox')
            ->spanBuilder('publish ' . $event->getType())
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setAttribute('messaging.destination.name', $this->brokerTransport)
            ->setAttribute('messaging.message.id', $event->getId())
            ->startSpan();
        $scope = $span->activate();
        try {
            $carrier = [];
            TraceContextPropagator::getInstance()->inject($carrier);
            /** @var array<string, string> $carrier the propagator writes header names and values */
            $extensions = array_filter(
                ['traceparent' => $carrier['traceparent'] ?? $recorded] + $event->getExtensions(),
                static fn (mixed $value): bool => $value !== null,
            );
            $forwarded = CloudEventImmutable::createFromInterface($event)->withExtensions($extensions);

            $this->bus->dispatch(new CloudEventMessage($forwarded), [
                new TransportNamesStamp([$this->brokerTransport]),
                // 0 = AMQP_NOPARAM, written out so the stamp needs no ext-amqp where it is created.
                new AmqpStamp($event->getType(), 0, [
                    'content_type' => 'application/cloudevents+json',
                    'delivery_mode' => 2,
                    'message_id' => $event->getId(),
                ]),
            ]);
            $this->logger->info('Event sent to the broker', ['type' => $event->getType(), 'eventId' => $event->getId()]);
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
