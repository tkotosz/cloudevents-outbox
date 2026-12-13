<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Pdo;

use CloudEvents\Serializers\JsonSerializer;
use CloudEvents\V1\CloudEventInterface;
use DateTimeZone;
use PDO;
use Tkotosz\CloudEventsOutbox\Outbox;

/**
 * The outbox as a table of the application's own database, written through the same PDO
 * connection as the change, inside its transaction: the change and its event are saved together
 * or not at all. `OutboxRelay` sends the stored events on.
 *
 * The table (the application's migration makes it; the SQL is the database's own):
 *
 * ```sql
 * CREATE TABLE outbox (
 *     id VARCHAR(36) PRIMARY KEY,      -- the event's id
 *     type VARCHAR(255) NOT NULL,      -- the event's type
 *     event TEXT NOT NULL,             -- the event as CloudEvents JSON (structured mode)
 *     recorded_at VARCHAR(32) NOT NULL -- the event's time, UTC, ISO 8601
 * );
 * ```
 */
final readonly class PdoOutbox implements Outbox
{
    public function __construct(private PDO $pdo, private string $table = 'outbox')
    {
    }

    /** @throws RecordedOutsideTransaction when no transaction is open on the connection */
    public function store(CloudEventInterface $event): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new RecordedOutsideTransaction(sprintf(
                'The event "%s" was recorded outside a database transaction; '
                . 'record it inside the transaction of the change it describes.',
                $event->getType(),
            ));
        }
        $time = $event->getTime();
        $recordedAt = $time === null
            ? gmdate('Y-m-d\TH:i:s.v\Z')
            : $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $this->pdo->prepare("INSERT INTO $this->table (id, type, event, recorded_at) VALUES (?, ?, ?, ?)")->execute([
            $event->getId(),
            $event->getType(),
            JsonSerializer::create()->serializeStructured($event),
            $recordedAt,
        ]);
    }
}
