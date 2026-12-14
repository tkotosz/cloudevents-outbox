<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Support;

use PDO;

/** An SQLite database in memory with the outbox and processed-events tables, as the README's SQL makes them. */
final class Sqlite
{
    public static function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(
            'CREATE TABLE outbox (id VARCHAR(36) PRIMARY KEY, type VARCHAR(255) NOT NULL, event TEXT NOT NULL, '
            . 'recorded_at VARCHAR(32) NOT NULL)',
        );
        $pdo->exec(
            'CREATE TABLE processed_events (consumer VARCHAR(255) NOT NULL, event_id VARCHAR(255) NOT NULL, '
            . 'processed_at VARCHAR(32) NOT NULL, PRIMARY KEY (consumer, event_id))',
        );
        $pdo->exec('CREATE TABLE things (id TEXT PRIMARY KEY)');

        return $pdo;
    }
}
