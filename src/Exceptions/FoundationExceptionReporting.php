<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Exceptions;

use Illuminate\Foundation\Configuration\Exceptions;
use Throwable;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

final class FoundationExceptionReporting
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->dontReportDuplicates();
        $exceptions->context(static fn (Throwable $error): array => app(CorrelationLogContext::class)->identifiers($error));
    }
}
