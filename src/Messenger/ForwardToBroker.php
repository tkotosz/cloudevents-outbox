<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\V1\CloudEventImmutable;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Throwable;

/**
 * Message handler for the worker: takes each event from the outbox and sends it to the
 * broker's transport (an AMQP transport, for example a RabbitMQ topic exchange), with the
 * event type as the routing key.
 *
 * It sends inside a "publish <type>" producer span that continues the trace of the change
 * that recorded the event, and the sent event carries that span as its `traceparent` (and
 * `tracestate`), so a consumer's work joins the same trace. A failed send marks the span as
 * an error. The span comes from the given tracer provider, by default the global one;
 * without an OpenTelemetry SDK it is a no-op and the event keeps its recorded trace context.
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
        private readonly ?TracerProviderInterface $tracerProvider = null,
    ) {
    }

    public function __invoke(CloudEventMessage $message): void
    {
        $event = $message->event;
        $span = ($this->tracerProvider ?? Globals::tracerProvider())->getTracer('tkotosz/cloudevents-outbox')
            ->spanBuilder('publish ' . $event->getType())
            // The extensions carry the recorded trace under the header names the propagator reads.
            ->setParent(TraceContextPropagator::getInstance()->extract($event->getExtensions()))
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setAttribute('messaging.destination.name', $this->brokerTransport)
            ->setAttribute('messaging.message.id', $event->getId())
            ->startSpan();
        $scope = $span->activate();
        try {
            $carrier = [];
            TraceContextPropagator::getInstance()->inject($carrier);
            /** @var array<string, string> $carrier the propagator writes header names and values */
            // The span's trace context replaces the recorded one (a null removes the attribute);
            // with no valid span, the recorded one stays.
            $trace = isset($carrier['traceparent'])
                ? ['traceparent' => $carrier['traceparent'], 'tracestate' => $carrier['tracestate'] ?? null]
                : [];
            $forwarded = CloudEventImmutable::createFromInterface($event)->withExtensions($trace);

            $this->bus->dispatch(new CloudEventMessage($forwarded), [
                new TransportNamesStamp([$this->brokerTransport]),
                // 0 = AMQP_NOPARAM, written out so the stamp needs no ext-amqp where it is created.
                new AmqpStamp($event->getType(), 0, [
                    'content_type' => 'application/cloudevents+json',
                    'delivery_mode' => 2,
                    'message_id' => $event->getId(),
                ]),
            ]);
            $this->logger->info('Event sent to the broker', [
                'type' => $event->getType(),
                'eventId' => $event->getId(),
            ]);
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
