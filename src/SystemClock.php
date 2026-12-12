<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** The current time in UTC. */
final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
