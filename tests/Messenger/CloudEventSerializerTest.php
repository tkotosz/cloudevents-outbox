<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Messenger;

use CloudEvents\V1\CloudEvent;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventSerializer;

use function Safe\json_decode;

final class CloudEventSerializerTest extends TestCase
{
    public function testMessagesArePlainCloudEventsJsonAndComeBackTheSame(): void
    {
        $event = new CloudEvent(
            'id-1',
            'shop',
            'shop.order.placed',
            ['id' => 'order-1'],
            'application/json',
            null,
            'order-1',
            new DateTimeImmutable('2026-12-10T21:30:00Z'),
            ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'],
        );
        $serializer = new CloudEventSerializer();

        $encoded = $serializer->encode(new Envelope(new CloudEventMessage($event)));
        $json = json_decode($encoded['body'], true);
        $decoded = $serializer->decode($encoded)->getMessage();

        self::assertIsArray($json);
        self::assertSame('shop.order.placed', $json['type'] ?? null);
        self::assertSame(['id' => 'order-1'], $json['data'] ?? null);
        self::assertSame(
            [
                'Content-Type' => 'application/cloudevents+json',
                'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            ],
            $encoded['headers'],
        );
        self::assertInstanceOf(CloudEventMessage::class, $decoded);
        self::assertSame('id-1', $decoded->event->getId());
        self::assertSame(['id' => 'order-1'], $decoded->event->getData());
    }

    public function testTheRetryCountSurvivesTheTransportSoRetriesEnd(): void
    {
        $serializer = new CloudEventSerializer();
        $retried = new Envelope(new CloudEventMessage(new CloudEvent('id-1', 'shop', 'shop.order.placed')), [
            new RedeliveryStamp(2, new DateTimeImmutable('2026-12-10T21:30:00.250Z')),
        ]);

        $encoded = $serializer->encode($retried);
        $stamp = $serializer->decode($encoded)->last(RedeliveryStamp::class);

        self::assertSame(
            '{"count":2,"at":"2026-12-10T21:30:00.250+00:00"}',
            $encoded['headers']['X-Message-Redelivery'] ?? null,
        );
        self::assertSame(2, $stamp?->getRetryCount());
        self::assertSame(
            '2026-12-10T21:30:00.250+00:00',
            $stamp->getRedeliveredAt()->format(DateTimeInterface::RFC3339_EXTENDED),
        );
    }

    public function testAFirstDeliveryHasNoRetryCount(): void
    {
        $serializer = new CloudEventSerializer();

        $encoded = $serializer->encode(
            new Envelope(new CloudEventMessage(new CloudEvent('id-1', 'shop', 'shop.order.placed'))),
        );

        self::assertArrayNotHasKey('X-Message-Redelivery', $encoded['headers']);
        self::assertNull($serializer->decode($encoded)->last(RedeliveryStamp::class));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidRedeliveryHeaders(): iterable
    {
        yield 'not JSON' => ['2'];
        yield 'no count' => ['{"at":"2026-12-10T21:30:00Z"}'];
        yield 'count not a number' => ['{"count":"2","at":"2026-12-10T21:30:00Z"}'];
        yield 'not a time' => ['{"count":2,"at":"soon"}'];
        yield 'not a string' => [2];
    }

    #[DataProvider('invalidRedeliveryHeaders')]
    public function testRefusesAnInvalidRetryHeader(mixed $header): void
    {
        $serializer = new CloudEventSerializer();
        $encoded = $serializer->encode(
            new Envelope(new CloudEventMessage(new CloudEvent('id-1', 'shop', 'shop.order.placed'))),
        );

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessageIsOrContains('Invalid X-Message-Redelivery header');

        $serializer->decode(['body' => $encoded['body'], 'headers' => ['X-Message-Redelivery' => $header]]);
    }

    public function testRefusesBodiesThatAreNotCloudEvents(): void
    {
        try {
            (new CloudEventSerializer())->decode(['body' => '{"hello": "world"}']);
            self::fail('Expected MessageDecodingFailedException.');
        } catch (MessageDecodingFailedException $e) {
            self::assertNotNull($e->getPrevious());
            self::assertSame('Not a CloudEvent: ' . $e->getPrevious()->getMessage(), $e->getMessage());
        }
    }

    public function testRefusesToEncodeOtherMessages(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CloudEventSerializer())->encode(new Envelope(new stdClass()));
    }
}
