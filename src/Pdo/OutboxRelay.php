<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Pdo;

use CloudEvents\Serializers\JsonDeserializer;
use CloudEvents\V1\CloudEventInterface;
use PDO;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\Publisher;
use UnexpectedValueException;

/**
 * Sends the events `PdoOutbox` stored, oldest first, and removes each one once the publisher took
 * it. Run by a worker, again and again. Delivery is at least once: a crash between publishing and
 * removing sends that event again on the next run, so consumers deduplicate by the event's id.
 */
final readonly class OutboxRelay
{
    public function __construct(private PDO $pdo, private Publisher $publisher, private string $table = 'outbox')
    {
    }

    /**
     * Sends up to `$limit` stored events.
     *
     * @param int<1, max> $limit
     * @return int how many it sent
     * @throws RuntimeException when the publisher refuses one: it and the ones after it stay stored
     */
    public function relay(int $limit = 100): int
    {
        $rows = $this->pdo->query("SELECT id, event FROM $this->table ORDER BY recorded_at, id LIMIT $limit");
        $sent = 0;
        foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['event'] ?? null)) {
                continue;
            }
            $this->publisher->publish(self::event($row['event']));
            $this->pdo->prepare("DELETE FROM $this->table WHERE id = ?")->execute([$row['id']]);
            ++$sent;
        }

        return $sent;
    }

    /**
     * How many events wait to be sent: a gauge for the service's metrics (an outbox that does not
     * drain means the relay or the broker is down).
     */
    public function pending(): int
    {
        $count = $this->pdo->query("SELECT COUNT(*) FROM $this->table");

        return $count === false ? 0 : (int) $count->fetchColumn();
    }

    /** @throws UnexpectedValueException when the stored JSON is not a CloudEvent */
    private static function event(string $json): CloudEventInterface
    {
        $event = JsonDeserializer::create()->deserializeStructured($json);
        if (!$event instanceof CloudEventInterface) {
            throw new UnexpectedValueException('A stored event is not a CloudEvents 1.0 event');
        }

        return $event;
    }
}
