<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Pdo;

use CloudEvents\V1\CloudEvent;
use CloudEvents\V1\CloudEventInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\Pdo\Deduplication;
use Tkotosz\CloudEventsOutbox\Tests\Support\Sqlite;

/** An event's work done once per consumer, recorded in the work's own transaction. */
final class DeduplicationTest extends TestCase
{
    public function testTheWorkRunsOncePerConsumer(): void
    {
        $pdo = Sqlite::database();
        $once = new Deduplication($pdo);
        $event = new CloudEvent('e1', 'shop', 'shop.thing.created');
        $work = static function (CloudEventInterface $event) use ($pdo): void {
            $pdo->prepare('INSERT INTO things (id) VALUES (?)')->execute([$event->getId()]);
        };

        self::assertTrue($once->once('mailer', $event, $work));
        self::assertFalse($once->once('mailer', $event, $work), 'a repeat');
        self::assertTrue($once->once('search', $event, static fn (): null => null), 'another consumer');
        self::assertSame(1, self::rows($pdo, 'things'));
        self::assertSame(2, self::rows($pdo, 'processed_events'));
        self::assertFalse($pdo->inTransaction());
    }

    public function testWorkThatFailsRecordsNothingSoTheEventIsTriedAgain(): void
    {
        $pdo = Sqlite::database();
        $once = new Deduplication($pdo);
        $event = new CloudEvent('e1', 'shop', 'shop.thing.created');

        try {
            $once->once('mailer', $event, static function () use ($pdo): void {
                $pdo->exec("INSERT INTO things (id) VALUES ('half')");
                throw new RuntimeException('the mail server is down');
            });
            self::fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('the mail server is down', $e->getMessage());
        }

        self::assertSame(0, self::rows($pdo, 'things'));
        self::assertSame(0, self::rows($pdo, 'processed_events'));
        self::assertFalse($pdo->inTransaction());
        self::assertTrue($once->once('mailer', $event, static fn (): null => null));
    }

    public function testAnotherDatabaseErrorIsNotTakenForARepeat(): void
    {
        $pdo = Sqlite::database();
        $pdo->exec('DROP TABLE processed_events');

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageIsOrContains('processed_events');
        new Deduplication($pdo)->once('mailer', new CloudEvent('e1', 'shop', 'shop.x.y'), static fn (): null => null);
    }

    private static function rows(PDO $pdo, string $table): int
    {
        $count = $pdo->query("SELECT COUNT(*) FROM $table");
        self::assertNotFalse($count);

        return (int) $count->fetchColumn();
    }
}
