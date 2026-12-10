<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Support;

use CloudEvents\V1\CloudEventInterface;
use Tkotosz\CloudEventsOutbox\Outbox;

/** An outbox that keeps the events in a list. */
final class ListOutbox implements Outbox
{
    /** @var list<CloudEventInterface> */
    public array $events = [];

    public function store(CloudEventInterface $event): void
    {
        $this->events[] = $event;
    }
}
