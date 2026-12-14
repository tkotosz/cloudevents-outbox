<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Amqp;

use AMQPChannel;
use AMQPExchange;
use AMQPExchangeException;
use AMQPQueue;
use CloudEvents\V1\CloudEvent;
use CloudEvents\V1\CloudEventInterface;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpConsumer;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpPublisher;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpUrl;
use UnexpectedValueException;

/**
 * Publishing and consuming through a real RabbitMQ: `AMQP_TEST_URL`
 * (amqp://guest:guest@localhost:5672/%2f in CI); skipped without it. Each test uses an exchange
 * and queues of its own, deleted at the end. What a consumer acknowledged or dropped is checked
 * from a second connection: a message left unacknowledged goes back on the queue when its
 * connection closes.
 */
#[RequiresPhpExtension('amqp')]
final class AmqpTest extends TestCase
{
    private string $url;

    private AMQPChannel $channel;

    private string $exchange;

    /** @var list<string> */
    private array $queues = [];

    protected function setUp(): void
    {
        $url = getenv('AMQP_TEST_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('No broker: set AMQP_TEST_URL');
        }
        $this->url = $url;
        $this->channel = AmqpUrl::channel($url);
        $this->exchange = 'test-events-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!isset($this->url)) {
            return;
        }
        $channel = AmqpUrl::channel($this->url);
        foreach ($this->queues as $name) {
            $queue = new AMQPQueue($channel);
            $queue->setName($name);
            $queue->delete();
        }
        new AMQPExchange($channel)->delete($this->exchange);
        $channel->getConnection()->disconnect();
        if ($this->channel->isConnected()) {
            $this->channel->getConnection()->disconnect();
        }
    }

    public function testAPublishedEventReachesTheConsumersWhosePatternsMatch(): void
    {
        $things = $this->consumer(['shop.thing.*']);
        $deletions = $this->consumer(['*.*.deleted']);
        $publisher = new AmqpPublisher($this->channel, $this->exchange);

        $publisher->publish(self::event('e1', 'shop.thing.created'));
        $publisher->publish(self::event('e2', 'shop.thing.deleted'));
        $publisher->publish(self::event('e3', 'shop.order.deleted'));

        $seen = [];
        self::assertSame(2, $things->receive(static function (CloudEventInterface $e) use (&$seen): void {
            $seen[] = $e->getId();
        }, 10));
        self::assertSame(['e1', 'e2'], $seen);
        self::assertSame(2, $deletions->receive(static fn (): null => null, 10));
    }

    public function testAHandledEventIsAcknowledged(): void
    {
        $consumer = $this->consumer(['#']);
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));

        self::assertSame(1, $consumer->receive(static fn (): null => null, 10));
        $this->channel->getConnection()->disconnect();

        self::assertSame(0, $this->waiting(), 'not back on the queue once its connection closed');
    }

    public function testItTakesAtMostTheNumberAskedFor(): void
    {
        $consumer = $this->consumer(['#']);
        $publisher = new AmqpPublisher($this->channel, $this->exchange);
        $publisher->publish(self::event('e1', 'shop.thing.created'));
        $publisher->publish(self::event('e2', 'shop.thing.created'));

        self::assertSame(1, $consumer->receive(static fn (): null => null, 1));
        self::assertSame(1, $consumer->receive(static fn (): null => null, 10));
    }

    public function testTheMessageIsPlainCloudEventsJsonWithItsTypeAsRoutingKeyAndTheTraceInTheHeaders(): void
    {
        $this->consumer(['#']);
        $publisher = new AmqpPublisher($this->channel, $this->exchange);
        $traceparent = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';
        $traced = ['traceparent' => $traceparent, 'tracestate' => 'a=1'];
        $publisher->publish(self::event('e1', 'shop.thing.created', $traced));
        $publisher->publish(self::event('e2', 'shop.thing.created'));

        $queue = new AMQPQueue($this->channel);
        $queue->setName($this->queues[0]);
        $first = $queue->get(AMQP_AUTOACK);
        $plain = $queue->get(AMQP_AUTOACK);

        self::assertNotNull($first);
        self::assertNotNull($plain);
        self::assertSame('shop.thing.created', $first->getRoutingKey());
        self::assertSame('application/cloudevents+json', $first->getContentType());
        self::assertSame('e1', $first->getMessageId());
        self::assertSame(2, $first->getDeliveryMode());
        self::assertSame($traced, $first->getHeaders());
        self::assertSame([], $plain->getHeaders(), 'no header for a missing extension');
        $json = json_decode($first->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame(
            ['1.0', 'e1', 'shop', 'shop.thing.created'],
            [$json['specversion'], $json['id'], $json['source'], $json['type']],
        );
    }

    public function testThePublisherDeclaresTheExchangeItselfDurableAndTopic(): void
    {
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));

        $exchange = new AMQPExchange($this->channel);
        $exchange->setName($this->exchange);
        $exchange->setType(AMQP_EX_TYPE_TOPIC);
        $exchange->setFlags(AMQP_DURABLE | AMQP_PASSIVE);
        try {
            $exchange->declareExchange(); // passive: only checks that it exists as said
        } catch (AMQPExchangeException $e) {
            self::fail('No durable topic exchange: ' . $e->getMessage());
        }
        self::addToAssertionCount(1);
    }

    public function testAnEventTheBrokerRefusesIsSaid(): void
    {
        $exchange = new AMQPExchange($this->channel);
        $exchange->setName($this->exchange);
        $exchange->setType(AMQP_EX_TYPE_FANOUT);
        $exchange->declareExchange(); // a fanout one: the publisher's topic declaration is refused

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The broker did not take the event "shop.thing.created"');
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));
    }

    public function testAHandlerThatThrowsLeavesTheEventForTheNextRound(): void
    {
        $consumer = $this->consumer(['#']);
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));

        try {
            $consumer->receive(static fn () => throw new RuntimeException('not now'), 10);
            self::fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('not now', $e->getMessage());
        }

        $ids = [];
        self::assertSame(1, $consumer->receive(static function (CloudEventInterface $e) use (&$ids): void {
            $ids[] = $e->getId();
        }, 10));
        self::assertSame(['e1'], $ids);
    }

    public function testAMessageThatIsNoCloudEventIsDropped(): void
    {
        $consumer = $this->consumer(['#']);
        $exchange = new AMQPExchange($this->channel);
        $exchange->setName($this->exchange);
        $exchange->publish('not json', 'shop.thing.created');

        try {
            $consumer->receive(static fn (): null => null, 10);
            self::fail('The message was taken for an event');
        } catch (UnexpectedValueException $e) {
            self::assertSame("A message on {$this->queues[0]} is no CloudEvent and was dropped", $e->getMessage());
            self::assertSame(0, $e->getCode());
            self::assertNotNull($e->getPrevious(), 'why it is none');
        }
        $this->channel->getConnection()->disconnect();

        self::assertSame(0, $this->waiting(), 'dropped, not back on the queue');
    }

    /** @param list<string> $patterns */
    private function consumer(array $patterns): AmqpConsumer
    {
        $name = 'test-' . bin2hex(random_bytes(4));
        $this->queues[] = $name;
        $consumer = new AmqpConsumer($this->channel, $name, $patterns, $this->exchange);
        $consumer->setUp();

        return $consumer;
    }

    /** How many messages wait on the first queue, seen from a connection of its own. */
    private function waiting(): int
    {
        $channel = AmqpUrl::channel($this->url);
        $queue = new AMQPQueue($channel);
        $queue->setName($this->queues[0]);
        $queue->setFlags(AMQP_DURABLE | AMQP_PASSIVE);
        $count = $queue->declareQueue();
        $channel->getConnection()->disconnect();

        return $count;
    }

    /** @param array<string, string> $extensions */
    private static function event(string $id, string $type, array $extensions = []): CloudEvent
    {
        return new CloudEvent($id, 'shop', $type, ['id' => 't1'], 'application/json', extensions: $extensions);
    }
}
