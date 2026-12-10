<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Messenger;

use CloudEvents\V1\CloudEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventSerializer;

final class CloudEventSerializerTest extends TestCase
{
    public function testMessagesArePlainCloudEventsJsonAndComeBackTheSame(): void
    {
        $event = new CloudEvent('id-1', 'shop', 'shop.order.placed', ['id' => 'order-1'], 'application/json', null, 'order-1', new \DateTimeImmutable('2026-12-10T21:30:00Z'), ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01']);
        $serializer = new CloudEventSerializer();

        $encoded = $serializer->encode(new Envelope(new CloudEventMessage($event)));
        $json = json_decode($encoded['body'], true);
        $decoded = $serializer->decode($encoded)->getMessage();

        self::assertIsArray($json);
        self::assertSame('shop.order.placed', $json['type'] ?? null);
        self::assertSame(['id' => 'order-1'], $json['data'] ?? null);
        self::assertSame(['Content-Type' => 'application/cloudevents+json', 'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'], $encoded['headers']);
        self::assertInstanceOf(CloudEventMessage::class, $decoded);
        self::assertSame('id-1', $decoded->event->getId());
        self::assertSame(['id' => 'order-1'], $decoded->event->getData());
    }

    public function testRefusesBodiesThatAreNotCloudEvents(): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        (new CloudEventSerializer())->decode(['body' => '{"hello": "world"}']);
    }

    public function testRefusesToEncodeOtherMessages(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CloudEventSerializer())->encode(new Envelope(new \stdClass()));
    }
}
