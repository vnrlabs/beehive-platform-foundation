<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

/** @internal */
final readonly class QueueCorrelation
{
    public function __construct(
        private Repository $context,
        private Config $config,
        private CorrelationLogContext $logs,
        private PrincipalScope $principal,
    ) {}

    public function processing(JobProcessing $event): void
    {
        if ($this->isAsynchronous($event->connectionName)) {
            $this->principal->clear();
            $this->context->forget(RequestIdScope::REQUEST_KEY);
        }
    }

    public function attempted(JobAttempted $event): void
    {
        if ($this->isAsynchronous($event->connectionName)) {
            if ($event->exception !== null) {
                $this->logs->rememberAttempt($event->exception);
            }

            $this->principal->clear();
            $this->context->forget([RequestIdScope::REQUEST_KEY, RequestIdScope::CORRELATION_KEY]);
        }
    }

    private function isAsynchronous(string $connection): bool
    {
        return $this->config->get("queue.connections.{$connection}.driver") !== 'sync';
    }
}
