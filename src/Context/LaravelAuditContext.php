<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use Illuminate\Contracts\Container\Container;
use Illuminate\Log\Context\Repository;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\RequestContext;

/** @internal */
final readonly class LaravelAuditContext
{
    public function __construct(private Container $app) {}

    public function snapshot(): AuditContext
    {
        $trusted = $this->app->bound(AuditContext::class) ? $this->app->make(AuditContext::class) : null;
        $request = $this->app->bound(RequestContext::class) ? $this->app->make(RequestContext::class) : null;
        $principal = $trusted === null && $this->app->bound(PrincipalContext::class)
            ? $this->app->make(PrincipalContext::class)->principal()
            : null;
        $native = $this->app->bound(Repository::class) ? $this->app->make(Repository::class) : null;

        return new AuditContext(
            occurredAt: $trusted?->occurredAt,
            actor: $trusted === null ? $principal?->actor : $trusted->actor,
            requestId: $trusted?->requestId ?? $request?->requestId(),
            correlationId: $trusted?->correlationId ?? $request?->correlationId(),
            operationId: $trusted?->operationId ?? $this->identifier($native?->get('operation_id')),
            tenantId: $trusted?->tenantId ?? $this->identifier($native?->get('tenant_id')),
            effectiveActor: $trusted?->effectiveActor,
        );
    }

    private function identifier(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
