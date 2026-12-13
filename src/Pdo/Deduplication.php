<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Pdo;

use CloudEvents\V1\CloudEventInterface;
use PDO;
use PDOException;
use Throwable;

/**
 * An event handled once per consumer, though the broker may deliver it again: the event's id is
 * recorded in the same transaction as the work it caused, so the work is done and recorded
 * together, or neither. A repeat finds the id there and does nothing.
 *
 * The table (the application's migration makes it):
 *
 * ```sql
 * CREATE TABLE processed_events (
 *     consumer VARCHAR(255) NOT NULL,     -- who handled it (a queue's name)
 *     event_id VARCHAR(255) NOT NULL,     -- the event's id
 *     processed_at VARCHAR(32) NOT NULL,  -- UTC, ISO 8601
 *     PRIMARY KEY (consumer, event_id)
 * );
 * ```
 */
final readonly class Deduplication
{
    public function __construct(private PDO $pdo, private string $table = 'processed_events')
    {
    }

    /**
     * Runs the work for the event, in a transaction with the record of it, unless this consumer
     * handled it already.
     *
     * @param callable(CloudEventInterface): void $work its writes go through the same PDO connection
     * @return bool whether the work ran (false: a repeat)
     * @throws Throwable what the work throws: the transaction rolled back, nothing recorded
     */
    public function once(string $consumer, CloudEventInterface $event, callable $work): bool
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("INSERT INTO $this->table (consumer, event_id, processed_at) VALUES (?, ?, ?)")
                ->execute([$consumer, $event->getId(), gmdate('Y-m-d\TH:i:s.v\Z')]);
        } catch (PDOException $exception) {
            $this->pdo->rollBack();
            if (str_starts_with((string) $exception->getCode(), '23')) {
                return false; // integrity constraint: recorded already
            }
            throw $exception;
        }
        try {
            $work($event);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return true;
    }
}
