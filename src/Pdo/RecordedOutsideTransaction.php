<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Pdo;

use LogicException;

/** An event recorded with no database transaction open: the change and its event could be saved apart. */
final class RecordedOutsideTransaction extends LogicException
{
}
