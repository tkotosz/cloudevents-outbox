<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use PHPUnit\Framework\TestCase;
use Tkotosz\CloudEventsOutbox\TraceContext;

final class TraceContextTest extends TestCase
{
    public function testWithoutATraceNothingIsAdded(): void
    {
        self::assertSame(['traceparent' => null, 'tracestate' => null], (new TraceContext())->extensions());
    }

    public function testTheActiveSpanBecomesTheTraceparent(): void
    {
        $span = Span::wrap(SpanContext::create(
            '0af7651916cd43dd8448eb211c80319c',
            'b7ad6b7169203331',
            TraceFlags::SAMPLED,
        ));
        $scope = $span->activate();
        try {
            $extensions = (new TraceContext())->extensions();
        } finally {
            $scope->detach();
        }

        self::assertSame('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', $extensions['traceparent']);
    }
}
