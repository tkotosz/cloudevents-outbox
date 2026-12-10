<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\Serializers\JsonDeserializer;
use CloudEvents\Serializers\JsonSerializer;
use CloudEvents\V1\CloudEventInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Messenger serializer for CloudEventMessage: the message body is the plain CloudEvents JSON
 * (structured mode), so consumers in any language read it without knowing Messenger. The
 * trace context travels in the `traceparent` header as well.
 *
 * Use it for the outbox transport and the transport that sends to the broker.
 */
final class CloudEventSerializer implements SerializerInterface
{
    /** @param array{body?: string, headers?: array<string, mixed>} $encodedEnvelope */
    public function decode(array $encodedEnvelope): Envelope
    {
        try {
            $event = JsonDeserializer::create()->deserializeStructured($encodedEnvelope['body'] ?? '');
        } catch (\Throwable $e) {
            throw new MessageDecodingFailedException('Not a CloudEvent: ' . $e->getMessage(), 0, $e);
        }
        if (!$event instanceof CloudEventInterface) {
            throw new MessageDecodingFailedException('Only CloudEvents 1.0 are supported.');
        }

        return new Envelope(new CloudEventMessage($event));
    }

    /** @return array{body: string, headers: array<string, string>} */
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!$message instanceof CloudEventMessage) {
            throw new \InvalidArgumentException(sprintf('%s serializes only %s, not %s.', self::class, CloudEventMessage::class, $message::class));
        }
        $traceparent = $message->event->getExtension('traceparent');

        return [
            'body' => JsonSerializer::create()->serializeStructured($message->event),
            'headers' => array_filter([
                'Content-Type' => 'application/cloudevents+json',
                'traceparent' => is_string($traceparent) ? $traceparent : null,
            ], static fn (?string $value): bool => $value !== null),
        ];
    }
}
