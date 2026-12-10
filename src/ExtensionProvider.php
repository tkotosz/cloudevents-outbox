<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

/**
 * CloudEvents extension attributes added to every recorded event, read at the moment of
 * recording (for example the current trace or request).
 */
interface ExtensionProvider
{
    /**
     * @return array<string, bool|int|string|null> attribute name (lower-case letters and digits)
     *         => value; null leaves the attribute out
     */
    public function extensions(): array;
}
