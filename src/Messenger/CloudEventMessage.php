<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use CloudEvents\V1\CloudEventInterface;

/** A CloudEvent travelling through Symfony Messenger: from the outbox to the broker. */
final readonly class CloudEventMessage
{
    public function __construct(public CloudEventInterface $event)
    {
    }
}
