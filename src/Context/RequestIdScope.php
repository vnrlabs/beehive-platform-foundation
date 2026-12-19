<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use Closure;
use Illuminate\Log\Context\Repository;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\RequestId;

final readonly class RequestIdScope
{
    public const string REQUEST_KEY = 'request_id';

    public const string CORRELATION_KEY = 'correlation_id';

    public function __construct(private Repository $context) {}

    public function begin(?RequestId $request, ?CorrelationId $correlation): void
    {
        $this->clear();

        if ($request !== null) {
            $this->context->add(self::REQUEST_KEY, $request->value);
        }

        if ($correlation !== null) {
            $this->context->add(self::CORRELATION_KEY, $correlation->value);
        }
    }

    public function clear(): void
    {
        $this->context->forget([self::REQUEST_KEY, self::CORRELATION_KEY]);
    }

    public function run(?RequestId $request, ?CorrelationId $correlation, Closure $work): mixed
    {
        $this->begin($request, $correlation);

        try {
            return $work();
        } finally {
            $this->clear();
        }
    }
}
