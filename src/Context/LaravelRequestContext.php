<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use Illuminate\Log\Context\Repository;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformContracts\RequestId;

final readonly class LaravelRequestContext implements RequestContext
{
    public function __construct(private Repository $context) {}

    public function requestId(): ?RequestId
    {
        $value = $this->context->get(RequestIdScope::REQUEST_KEY);

        return is_string($value) ? new RequestId($value) : null;
    }

    public function correlationId(): ?CorrelationId
    {
        $value = $this->context->get(RequestIdScope::CORRELATION_KEY);

        return is_string($value) ? new CorrelationId($value) : null;
    }
}
