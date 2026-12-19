<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Telemetry;

use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\SpanInterface;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

final readonly class OpenTelemetryCorrelation
{
    public function __construct(private CorrelationLogContext $context) {}

    public function enrichSpan(SpanInterface $span): void
    {
        $ids = $this->context->identifiers();
        $span->setAttribute(RequestIdScope::REQUEST_KEY, $ids[RequestIdScope::REQUEST_KEY] ?? null);
        $span->setAttribute(RequestIdScope::CORRELATION_KEY, $ids[RequestIdScope::CORRELATION_KEY] ?? null);
    }

    public function enrichLog(LogRecord $record): void
    {
        $ids = $this->context->identifiers();
        $record->setAttribute(RequestIdScope::REQUEST_KEY, $ids[RequestIdScope::REQUEST_KEY] ?? null);
        $record->setAttribute(RequestIdScope::CORRELATION_KEY, $ids[RequestIdScope::CORRELATION_KEY] ?? null);
    }
}
