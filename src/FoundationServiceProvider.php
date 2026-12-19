<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation;

use Composer\InstalledVersions;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Container\Container;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformFoundation\Context\LaravelPrincipalContext;
use VnrLabs\Beehive\PlatformFoundation\Context\LaravelRequestContext;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;
use VnrLabs\Beehive\PlatformFoundation\Context\QueueCorrelation;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

final class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CorrelationLogContext::class);
        $this->app->singletonIf(PermissionCatalog::class, static fn (Container $app): PermissionCatalog => new PermissionCatalog(
            static fn (): iterable => $app->tagged('beehive.permissions'),
        ));
        $this->app->singleton(ProblemMappingRegistry::class, static function ($app): ProblemMappingRegistry {
            $registry = new ProblemMappingRegistry;
            foreach ($app['config']->get('platform-foundation.exception_mappings', []) as $mapping) {
                $registry->register(...$mapping);
            }

            return $registry;
        });
        $this->app->scoped(PrincipalScope::class);
        $this->app->scoped(PrincipalContext::class, LaravelPrincipalContext::class);
        $this->app->scoped(RequestContext::class, LaravelRequestContext::class);
        $this->mergeConfigFrom(__DIR__.'/../config/platform-foundation.php', 'platform-foundation');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'platform-foundation');
        $this->loadTranslationsFrom(InstalledVersions::getInstallPath('vnrlabs/platform-contracts').'/lang', 'platform-contracts');

        $this->app['events']->listen(Logout::class, static fn () => app(PrincipalScope::class)->clear());
        $this->app['events']->listen(JobProcessing::class, QueueCorrelation::class.'@processing');
        $this->app['events']->listen(JobAttempted::class, QueueCorrelation::class.'@attempted');
    }
}
