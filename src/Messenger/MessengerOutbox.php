<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\V1\CloudEventInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Tkotosz\CloudEventsOutbox\Outbox;

/**
 * The outbox as a Messenger transport: the event is dispatched as a CloudEventMessage, which
 * the application routes to a transport that stores it in its own database, such as
 * Messenger's Doctrine transport on the same connection. Stored there, it is saved in the
 * same transaction as the change it describes.
 *
 * Given that database connection, it refuses events recorded outside a transaction, where
 * the change and its event could be saved apart.
 */
final class MessengerOutbox implements Outbox
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ?Connection $connection = null,
    ) {
    }

    /** @throws RecordedOutsideTransaction */
    public function store(CloudEventInterface $event): void
    {
        if ($this->connection !== null && !$this->connection->isTransactionActive()) {
            throw new RecordedOutsideTransaction(sprintf(
                'The event "%s" was recorded outside a database transaction; '
                . 'record it inside the transaction of the change it describes.',
                $event->getType(),
            ));
        }
        $this->bus->dispatch(new CloudEventMessage($event));
    }
}
