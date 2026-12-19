<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PackageIdentityResolver;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinition;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;
use VnrLabs\Beehive\PlatformFoundation\PackageBindings;

final class PermissionBindingsTest extends TestCase
{
    public function test_manifest_bound_contributors_get_distinct_owners_and_translated_audit_labels(): void
    {
        $app = $this->bootHost();
        $taskIdentity = $this->manifestIdentity('example/task-board');
        $reportIdentity = $this->manifestIdentity('partner/reports');
        PackageBindings::register($app, $taskIdentity, FoundationTaskContributor::class);
        PackageBindings::register($app, $reportIdentity, FoundationReportContributor::class);
        $app->tag([FoundationTaskContributor::class, FoundationReportContributor::class], 'beehive.permissions');

        $definitions = $app->make(PermissionCatalog::class)->auditReadPermissions();
        self::assertSame(['reports.audit.read', 'task-board.audit.read'], array_keys($definitions));
        self::assertSame('example/task-board', $definitions['task-board.audit.read']->packageName);
        self::assertSame('partner/reports', $definitions['reports.audit.read']->packageName);
        $task = $app->make(FoundationTaskContributor::class);
        self::assertSame($taskIdentity, $task->identity);
        self::assertSame($reportIdentity, $app->make(FoundationReportContributor::class)->identity);
        self::assertSame('example/task-board', new AuditEntryFactory($task->identity)->create('task.updated', 'task', '12')->build()->packageName);

        $translator = $app['translator'];
        $translator->addLines(['fixtures.reports_audit' => 'Read report history', 'fixtures.reports_group' => 'Reports'], 'en');
        self::assertSame('Read audit entries', $translator->get($definitions['task-board.audit.read']->translationKey, locale: 'en'));
        self::assertSame('Audit', $translator->get($definitions['task-board.audit.read']->groupKey, locale: 'en'));
        self::assertSame('Read report history', $translator->get($definitions['reports.audit.read']->translationKey, locale: 'en'));
        self::assertSame('Reports', $translator->get($definitions['reports.audit.read']->groupKey, locale: 'en'));
    }

    public function test_resolved_catalogue_uses_current_tags_and_container_bindings(): void
    {
        $app = $this->bootHost();
        $catalogue = $app->make(PermissionCatalog::class);
        self::assertSame([], $catalogue->discover());

        $app->instance('fixture.live-permissions', $this->contributor('fixture.task.read'));
        $app->tag('fixture.live-permissions', 'beehive.permissions');
        self::assertSame(['fixture.task.read'], array_keys($catalogue->discover()));

        $app->instance('fixture.live-permissions', $this->contributor('fixture.task.delete'));
        $app->instance('fixture.more-permissions', $this->contributor('fixture.task.create'));
        $app->tag('fixture.more-permissions', 'beehive.permissions');
        self::assertSame(['fixture.task.create', 'fixture.task.delete'], array_keys($catalogue->discover()));

        $app->instance('fixture.more-permissions', $this->contributor('fixture.task.delete'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('platform-contracts::exceptions.duplicate_permission_definition');
        $catalogue->discover();
    }

    public function test_explicit_host_catalogues_before_or_after_provider_registration_are_supported(): void
    {
        $first = new PermissionCatalog([$this->contributor('host.task.read')]);
        $app = $this->bootHost($first);
        self::assertSame($first, $app->make(PermissionCatalog::class));

        $second = new PermissionCatalog([]);
        $app->instance(PermissionCatalog::class, $second);
        self::assertSame($second, $app->make(PermissionCatalog::class));
    }

    private function bootHost(?PermissionCatalog $catalogue = null): Application
    {
        $app = Application::configure(basePath: getcwd())->create();
        if ($catalogue !== null) {
            $app->instance(PermissionCatalog::class, $catalogue);
        }

        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }

        return $app;
    }

    private function manifestIdentity(string $name): PackageIdentity
    {
        $manifest = tempnam(sys_get_temp_dir(), 'beehive-identity-');
        try {
            file_put_contents($manifest, json_encode(['name' => $name], JSON_THROW_ON_ERROR));

            return PackageIdentityResolver::fromManifest($manifest);
        } finally {
            unlink($manifest);
        }
    }

    private function contributor(string $ability): PermissionContributor
    {
        return new class($ability) implements PermissionContributor
        {
            public function __construct(private readonly string $ability) {}

            public function permissions(): iterable
            {
                yield new PermissionDefinition($this->ability, 'fixtures.label');
            }
        };
    }
}

final readonly class FoundationTaskContributor implements PermissionContributor
{
    public function __construct(public PackageIdentity $identity, private PermissionDefinitionFactory $factory) {}

    public function permissions(): iterable
    {
        yield $this->factory->auditRead();
    }
}

final readonly class FoundationReportContributor implements PermissionContributor
{
    public function __construct(public PackageIdentity $identity, private PermissionDefinitionFactory $factory) {}

    public function permissions(): iterable
    {
        yield $this->factory->auditRead('fixtures.reports_audit', 'fixtures.reports_group');
    }
}
