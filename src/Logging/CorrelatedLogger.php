<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;

final class CorrelatedLogger extends AbstractLogger
{
    public function __construct(private LoggerInterface $logger, private CorrelationLogContext $correlation) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        unset($context[RequestIdScope::REQUEST_KEY], $context[RequestIdScope::CORRELATION_KEY]);

        $this->logger->log($level, $message, [
            ...$context,
            ...$this->correlation->identifiers($exception instanceof Throwable ? $exception : null),
        ]);
    }
}
