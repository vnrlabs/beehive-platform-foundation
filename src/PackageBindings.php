<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation;

use Illuminate\Contracts\Container\Container;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;
use VnrLabs\Beehive\PlatformFoundation\Context\LaravelAuditContext;

final class PackageBindings
{
    public static function register(Container $app, PackageIdentity $identity, string ...$consumers): void
    {
        $permissions = new PermissionDefinitionFactory($identity);

        $app->when($consumers)->needs(PackageIdentity::class)->give(static fn (): PackageIdentity => $identity);
        $app->when($consumers)->needs(PermissionDefinitionFactory::class)->give(static fn (): PermissionDefinitionFactory => $permissions);
        $app->when($consumers)->needs(AuditEntryFactory::class)->give(static fn (Container $app): AuditEntryFactory => new AuditEntryFactory(
            $identity,
            context: static fn (): AuditContext => $app->make(LaravelAuditContext::class)->snapshot(),
            recorder: static fn (): ?AuditRecorder => $app->bound(AuditRecorder::class) ? $app->make(AuditRecorder::class) : null,
        ));
    }
}
