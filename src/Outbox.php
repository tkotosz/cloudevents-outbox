<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

use CloudEvents\V1\CloudEventInterface;

/**
 * Where recorded events wait to be sent: stored in the same transaction as the change they
 * describe, so a change and its event are saved together or not at all. Something else (a
 * worker) sends them on afterwards.
 */
interface Outbox
{
    public function store(CloudEventInterface $event): void;
}
