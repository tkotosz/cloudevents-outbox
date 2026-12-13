<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

use CloudEvents\V1\CloudEventInterface;
use RuntimeException;

/** Sends an event to the message broker, now: what the outbox's relay hands each stored event to. */
interface Publisher
{
    /** @throws RuntimeException when the broker does not take it */
    public function publish(CloudEventInterface $event): void;
}
