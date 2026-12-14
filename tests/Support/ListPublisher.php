<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests\Support;

use CloudEvents\V1\CloudEventInterface;
use RuntimeException;
use Tkotosz\CloudEventsOutbox\Publisher;

/** Keeps what it is given; refuses from the event of a type it is told to refuse. */
final class ListPublisher implements Publisher
{
    /** @var list<CloudEventInterface> */
    public array $events = [];

    public function __construct(private readonly ?string $refuse = null)
    {
    }

    public function publish(CloudEventInterface $event): void
    {
        if ($event->getType() === $this->refuse) {
            throw new RuntimeException('The broker is down');
        }
        $this->events[] = $event;
    }
}
