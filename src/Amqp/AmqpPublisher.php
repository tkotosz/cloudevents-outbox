<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Amqp;

use AMQPChannel;
use AMQPException;
use AMQPExchange;
use CloudEvents\Serializers\JsonSerializer;
use CloudEvents\V1\CloudEventInterface;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\Publisher;

/**
 * Publishes CloudEvents to a topic exchange as plain CloudEvents JSON (structured mode): the event's
 * type is the routing key, the message persistent, its id the event's id, its content type
 * `application/cloudevents+json`, and the event's `traceparent` (and `tracestate`) in the headers
 * too, so a consumer continues the trace. It declares the exchange (topic, durable) before its
 * first message.
 */
final class AmqpPublisher implements Publisher
{
    private ?AMQPExchange $exchange = null;

    public function __construct(private readonly AMQPChannel $channel, private readonly string $exchangeName = 'events')
    {
    }

    /** @throws RuntimeException when the broker does not take it */
    public function publish(CloudEventInterface $event): void
    {
        $headers = array_filter([
            'traceparent' => $event->getExtension('traceparent'),
            'tracestate' => $event->getExtension('tracestate'),
        ], is_string(...));
        try {
            $this->exchange()->publish(
                JsonSerializer::create()->serializeStructured($event),
                $event->getType(),
                AMQP_NOPARAM,
                [
                    'content_type' => 'application/cloudevents+json',
                    'delivery_mode' => AMQP_DELIVERY_MODE_PERSISTENT,
                    'message_id' => $event->getId(),
                    'headers' => $headers,
                ],
            );
        } catch (AMQPException $exception) {
            throw new RuntimeException(
                sprintf('The broker did not take the event "%s": %s', $event->getType(), $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /** @throws AMQPException */
    private function exchange(): AMQPExchange
    {
        if ($this->exchange === null) {
            $exchange = new AMQPExchange($this->channel);
            $exchange->setName($this->exchangeName);
            $exchange->setType(AMQP_EX_TYPE_TOPIC);
            $exchange->setFlags(AMQP_DURABLE);
            $exchange->declareExchange();
            $this->exchange = $exchange;
        }

        return $this->exchange;
    }
}
