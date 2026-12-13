<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Amqp;

use AMQPChannel;
use AMQPExchange;
use AMQPQueue;
use CloudEvents\V1\CloudEvent;
use CloudEvents\V1\CloudEventInterface;
use InvalidArgumentException;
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
 * and queues of its own, deleted at the end.
 */
#[RequiresPhpExtension('amqp')]
final class AmqpTest extends TestCase
{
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
        $this->channel = AmqpUrl::channel($url);
        $this->exchange = 'test-events-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!isset($this->channel)) {
            return;
        }
        foreach ($this->queues as $name) {
            $queue = new AMQPQueue($this->channel);
            $queue->setName($name);
            $queue->delete();
        }
        $exchange = new AMQPExchange($this->channel);
        $exchange->delete($this->exchange);
        $this->channel->getConnection()->disconnect();
    }

    public function testAPublishedEventReachesTheConsumersWhosePatternsMatchAndIsAcknowledged(): void
    {
        $things = $this->consumer(['shop.thing.*']);
        $deletions = $this->consumer(['*.*.deleted']);
        $publisher = new AmqpPublisher($this->channel, $this->exchange);

        $traceparent = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';
        $publisher->publish(self::event('e1', 'shop.thing.created', ['traceparent' => $traceparent]));
        $publisher->publish(self::event('e2', 'shop.thing.deleted'));
        $publisher->publish(self::event('e3', 'shop.order.deleted'));

        $seen = [];
        self::assertSame(2, $things->receive(static function (CloudEventInterface $e) use (&$seen): void {
            $seen[] = $e->getId() . ' ' . ($e->getExtension('traceparent') ?? '-');
        }));
        self::assertSame(
            ['e1 00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'e2 -'],
            $seen,
        );
        self::assertSame(0, $things->receive(static fn (): null => null), 'acknowledged: gone');
        self::assertSame(2, $deletions->receive(static fn (): null => null));
    }

    public function testTheMessageIsPlainCloudEventsJsonWithItsTypeAsRoutingKey(): void
    {
        $this->consumer(['#']);
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));

        $queue = new AMQPQueue($this->channel);
        $queue->setName($this->queues[0]);
        $message = $queue->get(AMQP_AUTOACK);

        self::assertNotNull($message);
        self::assertSame('shop.thing.created', $message->getRoutingKey());
        self::assertSame('application/cloudevents+json', $message->getContentType());
        self::assertSame('e1', $message->getMessageId());
        self::assertSame(2, $message->getDeliveryMode());
        $json = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame(
            ['1.0', 'e1', 'shop', 'shop.thing.created'],
            [$json['specversion'], $json['id'], $json['source'], $json['type']],
        );
    }

    public function testAHandlerThatThrowsLeavesTheEventForTheNextRound(): void
    {
        $consumer = $this->consumer(['#']);
        new AmqpPublisher($this->channel, $this->exchange)->publish(self::event('e1', 'shop.thing.created'));

        try {
            $consumer->receive(static fn () => throw new RuntimeException('not now'));
            self::fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('not now', $e->getMessage());
        }

        $ids = [];
        self::assertSame(1, $consumer->receive(static function (CloudEventInterface $e) use (&$ids): void {
            $ids[] = $e->getId();
        }));
        self::assertSame(['e1'], $ids);
    }

    public function testAMessageThatIsNoCloudEventIsDropped(): void
    {
        $consumer = $this->consumer(['#']);
        $exchange = new AMQPExchange($this->channel);
        $exchange->setName($this->exchange);
        $exchange->publish('not json', 'shop.thing.created');

        try {
            $consumer->receive(static fn (): null => null);
            self::fail('The message was taken for an event');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('is no CloudEvent and was dropped', $e->getMessage());
        }
        self::assertSame(0, $consumer->receive(static fn (): null => null));
    }

    public function testAUrlThatIsNotAmqpIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AmqpUrl::channel('http://localhost');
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

    /** @param array<string, string> $extensions */
    private static function event(string $id, string $type, array $extensions = []): CloudEvent
    {
        return new CloudEvent($id, 'shop', $type, ['id' => 't1'], 'application/json', extensions: $extensions);
    }
}
