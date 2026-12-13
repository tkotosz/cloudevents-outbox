<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Amqp;

use AMQPChannel;
use AMQPEnvelope;
use AMQPException;
use AMQPExchange;
use AMQPQueue;
use CloudEvents\Serializers\JsonDeserializer;
use CloudEvents\V1\CloudEventInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Takes CloudEvents from one durable queue, bound to a topic exchange by routing key patterns
 * (`files.file.*`, `*.*.deleted`), and hands each to a handler; the message is acknowledged only
 * once the handler returned. Delivery is at least once: a handler deduplicates by the event's id
 * where a repeat would matter (`Pdo\Deduplication`).
 *
 * `receive()` takes what is waiting and returns, so a worker can do other work between rounds (send
 * its outbox, run scheduled jobs) and stop between them.
 */
final class AmqpConsumer
{
    private ?AMQPQueue $queue = null;

    /**
     * @param string $queueName the consumer's own queue, named after it
     * @param list<string> $patterns the routing keys it listens to (`*` one word, `#` any words)
     */
    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly string $queueName,
        private readonly array $patterns,
        private readonly string $exchangeName = 'events',
    ) {
    }

    /**
     * Declares the exchange (topic, durable) and the queue (durable), and binds the patterns. Safe
     * to run again: what exists is kept.
     *
     * @throws AMQPException
     */
    public function setUp(): void
    {
        $this->queue();
    }

    /**
     * Hands up to `$max` waiting events to the handler, one at a time, and returns how many it
     * handled. A handler that throws leaves its message on the queue (returned to it, to be tried
     * again in a later round) and the exception goes on; a message that is no CloudEvent is
     * rejected (dropped) and said with an exception.
     *
     * @param callable(CloudEventInterface): void $handler
     * @param int<1, max> $max
     * @throws UnexpectedValueException when a message is no CloudEvent (it is dropped)
     * @throws AMQPException
     * @throws Throwable what the handler throws
     */
    public function receive(callable $handler, int $max = 100): int
    {
        $queue = $this->queue();
        $handled = 0;
        while ($handled < $max) {
            $message = $queue->get(AMQP_NOPARAM);
            if (!$message instanceof AMQPEnvelope) {
                break;
            }
            $tag = self::tag($message);
            $event = self::event($queue, $message, $tag);
            try {
                $handler($event);
            } catch (Throwable $exception) {
                $queue->nack($tag, AMQP_REQUEUE);
                throw $exception;
            }
            $queue->ack($tag);
            ++$handled;
        }

        return $handled;
    }

    /** @throws UnexpectedValueException when the broker gave a message without one (only a message from get() has it) */
    private static function tag(AMQPEnvelope $message): int
    {
        return $message->getDeliveryTag()
            ?? throw new UnexpectedValueException('A message from the queue has no delivery tag');
    }

    /** @throws UnexpectedValueException when it is not one (the message is rejected first) */
    private static function event(AMQPQueue $queue, AMQPEnvelope $message, int $tag): CloudEventInterface
    {
        try {
            $event = JsonDeserializer::create()->deserializeStructured($message->getBody());
        } catch (Throwable $exception) {
            $event = $exception;
        }
        if (!$event instanceof CloudEventInterface) {
            $queue->reject($tag, AMQP_NOPARAM);
            throw new UnexpectedValueException(
                sprintf('A message on %s is no CloudEvent and was dropped', (string) $queue->getName()),
                0,
                $event instanceof Throwable ? $event : null,
            );
        }

        return $event;
    }

    /** @throws AMQPException */
    private function queue(): AMQPQueue
    {
        if ($this->queue === null) {
            $exchange = new AMQPExchange($this->channel);
            $exchange->setName($this->exchangeName);
            $exchange->setType(AMQP_EX_TYPE_TOPIC);
            $exchange->setFlags(AMQP_DURABLE);
            $exchange->declareExchange();
            $queue = new AMQPQueue($this->channel);
            $queue->setName($this->queueName);
            $queue->setFlags(AMQP_DURABLE);
            $queue->declareQueue();
            foreach ($this->patterns as $pattern) {
                $queue->bind($this->exchangeName, $pattern);
            }
            $this->queue = $queue;
        }

        return $this->queue;
    }
}
