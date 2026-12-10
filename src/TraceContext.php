<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;

/**
 * The current OpenTelemetry trace as the `traceparent` (and `tracestate`) extension, from the
 * CloudEvents distributed tracing extension: whoever handles the event can continue the trace
 * of the change that recorded it. Without an active trace, nothing is added.
 */
final class TraceContext implements ExtensionProvider
{
    public function extensions(): array
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);
        /** @var array<string, string> $carrier the propagator writes header names and values */

        return [
            'traceparent' => $carrier['traceparent'] ?? null,
            'tracestate' => $carrier['tracestate'] ?? null,
        ];
    }
}
