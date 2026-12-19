<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Logging;

use Throwable;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;
use WeakMap;

final class CorrelationLogContext
{
    /** @var WeakMap<Throwable, array<string, string>> */
    private WeakMap $attempts;

    public function __construct()
    {
        $this->attempts = new WeakMap;
    }

    /** @return array<string, string> */
    public function identifiers(?Throwable $exception = null): array
    {
        if ($exception !== null && isset($this->attempts[$exception])) {
            return $this->attempts[$exception];
        }

        $context = app(RequestContext::class);

        return array_filter([
            RequestIdScope::REQUEST_KEY => $context->requestId()?->value,
            RequestIdScope::CORRELATION_KEY => $context->correlationId()?->value,
        ], static fn (?string $value): bool => $value !== null);
    }

    /** @internal */
    public function rememberAttempt(Throwable $exception): void
    {
        $this->attempts[$exception] = $this->identifiers();
    }
}
