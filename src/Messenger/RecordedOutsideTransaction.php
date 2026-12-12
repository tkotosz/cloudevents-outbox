<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Messenger;

use LogicException;

/** An event was recorded while no database transaction was open (see MessengerOutbox). */
final class RecordedOutsideTransaction extends LogicException
{
}
