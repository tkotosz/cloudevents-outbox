<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Amqp;

use AMQPChannel;
use AMQPConnection;
use AMQPConnectionException;
use InvalidArgumentException;
use Safe\Exceptions\UrlException;

use function Safe\parse_url;

/**
 * A connection to an AMQP 0-9-1 broker (RabbitMQ) from its URL,
 * `amqp://<user>:<password>@<host>:<port>/<vhost>` (the vhost URL-encoded: `%2f` for `/`), through
 * the PHP extension `amqp`.
 */
final readonly class AmqpUrl
{
    /**
     * A channel on a new connection, connected.
     *
     * @throws InvalidArgumentException when the URL is not an amqp:// one
     * @throws AMQPConnectionException when the broker cannot be reached or refuses the login
     */
    public static function channel(string $url): AMQPChannel
    {
        try {
            $parts = parse_url($url);
        } catch (UrlException) {
            $parts = [];
        }
        if (($parts['scheme'] ?? '') !== 'amqp' || !isset($parts['host'])) {
            throw new InvalidArgumentException('Not an AMQP URL (amqp://user:password@host:port/vhost)');
        }
        $connection = new AMQPConnection([
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 5672,
            'login' => rawurldecode($parts['user'] ?? 'guest'),
            'password' => rawurldecode($parts['pass'] ?? 'guest'),
            'vhost' => isset($parts['path']) && $parts['path'] !== '/' ? rawurldecode(substr($parts['path'], 1)) : '/',
        ]);
        $connection->connect();

        return new AMQPChannel($connection);
    }
}
