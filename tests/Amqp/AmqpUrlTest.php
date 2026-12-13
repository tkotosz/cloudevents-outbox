<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Amqp;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpUrl;

/** The connection's settings an amqp:// URL gives (no broker needed). */
final class AmqpUrlTest extends TestCase
{
    public function testEverythingGiven(): void
    {
        self::assertSame(
            ['host' => 'broker', 'port' => 5673, 'login' => 'hub user', 'password' => 'p@ss/w', 'vhost' => 'shop/eu'],
            AmqpUrl::credentials('amqp://hub%20user:p%40ss%2Fw@broker:5673/shop%2Feu'),
        );
    }

    public function testTheDefaults(): void
    {
        self::assertSame(
            ['host' => 'broker', 'port' => 5672, 'login' => 'guest', 'password' => 'guest', 'vhost' => '/'],
            AmqpUrl::credentials('amqp://broker'),
        );
        self::assertSame('/', AmqpUrl::credentials('amqp://broker/')['vhost']);
        self::assertSame('/', AmqpUrl::credentials('amqp://u:p@broker:5672/%2f')['vhost'], 'the encoded root vhost');
    }

    /** @return iterable<string, array{string}> */
    public static function notAmqp(): iterable
    {
        yield 'another scheme' => ['http://broker'];
        yield 'no host' => ['amqp:///vhost'];
        yield 'not a URL' => ['amqp://:80'];
    }

    #[DataProvider('notAmqp')]
    public function testAUrlThatIsNotAmqpIsRefused(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Not an AMQP URL');
        AmqpUrl::credentials($url);
    }
}
