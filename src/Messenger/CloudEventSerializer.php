<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\Serializers\JsonDeserializer;
use CloudEvents\Serializers\JsonSerializer;
use CloudEvents\V1\CloudEventInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Messenger serializer for CloudEventMessage: the message body is the plain CloudEvents JSON
 * (structured mode), so consumers in any language read it without knowing Messenger. The
 * trace context travels in the `traceparent` header as well.
 *
 * Of Messenger's stamps it keeps only the retry count (the RedeliveryStamp, as JSON in the
 * `X-Message-Redelivery` header), so a failing message is retried up to the transport's
 * `max_retries` and then goes to the failure transport. Leave the failure transport on
 * Messenger's default serializer: it keeps the stamps that describe the failure.
 *
 * Use it for the outbox transport and the transport that sends to the broker.
 */
final class CloudEventSerializer implements SerializerInterface
{
    private const string REDELIVERY_HEADER = 'X-Message-Redelivery';

    /** @param array{body?: string, headers?: array<string, mixed>} $encodedEnvelope */
    public function decode(array $encodedEnvelope): Envelope
    {
        try {
            $event = JsonDeserializer::create()->deserializeStructured($encodedEnvelope['body'] ?? '');
        } catch (Throwable $e) {
            throw new MessageDecodingFailedException('Not a CloudEvent: ' . $e->getMessage(), previous: $e);
        }
        if (!$event instanceof CloudEventInterface) {
            throw new MessageDecodingFailedException('Only CloudEvents 1.0 are supported.');
        }
        $redelivery = $encodedEnvelope['headers'][self::REDELIVERY_HEADER] ?? null;

        return new Envelope(
            new CloudEventMessage($event),
            $redelivery === null ? [] : [self::decodeRedelivery($redelivery)],
        );
    }

    /** @return array{body: string, headers: array<string, string>} */
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!$message instanceof CloudEventMessage) {
            throw new InvalidArgumentException(sprintf(
                '%s serializes only %s, not %s.',
                self::class,
                CloudEventMessage::class,
                $message::class,
            ));
        }
        $traceparent = $message->event->getExtension('traceparent');
        $redelivery = $envelope->last(RedeliveryStamp::class);

        return [
            'body' => JsonSerializer::create()->serializeStructured($message->event),
            'headers' => array_filter([
                'Content-Type' => 'application/cloudevents+json',
                'traceparent' => is_string($traceparent) ? $traceparent : null,
                self::REDELIVERY_HEADER => $redelivery === null ? null : json_encode([
                    'count' => $redelivery->getRetryCount(),
                    'at' => $redelivery->getRedeliveredAt()->format(DateTimeInterface::RFC3339_EXTENDED),
                ], JSON_THROW_ON_ERROR),
            ], static fn (?string $value): bool => $value !== null),
        ];
    }

    private static function decodeRedelivery(mixed $header): RedeliveryStamp
    {
        try {
            $redelivery = json_decode(is_string($header) ? $header : '', true, flags: JSON_THROW_ON_ERROR);
            if (
                !is_array($redelivery)
                || !is_int($redelivery['count'] ?? null)
                || !is_string($redelivery['at'] ?? null)
            ) {
                throw new UnexpectedValueException('expected {"count": int, "at": string}');
            }

            return new RedeliveryStamp($redelivery['count'], new DateTimeImmutable($redelivery['at']));
        } catch (Exception $e) {
            throw new MessageDecodingFailedException(
                sprintf('Invalid %s header: %s', self::REDELIVERY_HEADER, $e->getMessage()),
                previous: $e,
            );
        }
    }
}
