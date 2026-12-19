<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PackageIdentityResolver;
use VnrLabs\Beehive\PlatformContracts\PrincipalClaim;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformContracts\RequestId;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;
use VnrLabs\Beehive\PlatformFoundation\PackageBindings;

require_once __DIR__.'/FixtureDatabaseQueue.php';

final class AuditBindingsTest extends TestCase
{
    public function test_contextual_factories_record_under_their_own_manifest_and_current_recorder(): void
    {
        $app = $this->bootHost();
        PackageBindings::register($app, $this->manifestIdentity('example/task-board'), FoundationTaskPublisher::class);
        PackageBindings::register($app, $this->manifestIdentity('partner/reports'), FoundationReportPublisher::class);
        $tasks = $app->make(FoundationTaskPublisher::class)->audit;
        $reports = $app->make(FoundationReportPublisher::class)->audit;
        $first = new FoundationAuditRecorder;
        $second = new FoundationAuditRecorder;
        $pending = $tasks->create('task.updated', 'task', '12');
        self::assertSame('example/task-board', $pending->build()->packageName);
        $app->instance(AuditRecorder::class, $first);
        $pending->record();
        $app->instance(AuditRecorder::class, $second);
        $reports->create('report.created', 'report', '5')->record();

        self::assertCount(1, $first->entries);
        self::assertSame('example/task-board', $first->entries[0]->packageName);
        self::assertCount(1, $second->entries);
        self::assertSame('partner/reports', $second->entries[0]->packageName);

        $failure = new RuntimeException('fixture recording failure');
        $second->failure = $failure;
        try {
            $pending->record();
            self::fail('Expected the selected recorder to fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        $app->forgetInstance(AuditRecorder::class);
        self::assertSame('example/task-board', $pending->build()->packageName);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('platform-contracts::exceptions.audit_recorder_missing');
        $pending->record();
    }

    public function test_context_stays_fresh_across_trusted_request_and_job_scopes(): void
    {
        $app = $this->bootHost();
        PackageBindings::register($app, new PackageIdentity('example/task-board'), FoundationTaskPublisher::class);
        $factory = $app->make(FoundationTaskPublisher::class)->audit;
        $native = $app->make(Repository::class);
        $app->instance('request', Request::create('/?actor_id=client&effective_actor=client', server: [
            'HTTP_X_ACTOR_ID' => 'forged',
            'HTTP_X_EFFECTIVE_ACTOR' => 'forged',
            'HTTP_X_TENANT_ID' => 'forged',
        ]));
        $actor = new ActorReference('user', 'verified-1');
        $app->make(PrincipalScope::class)->publish(new PrincipalUser(
            $actor, 'oidc', 'fixture', 'verified-1', [new PrincipalClaim('effective_actor', 'claim', 'fixture')],
        ));
        $app->make(RequestIdScope::class)->begin(new RequestId('request-1'), new CorrelationId('corr-1'));
        $native->add(['operation_id' => 'op-1', 'tenant_id' => 'tenant-1']);
        $normal = $factory->create('task.updated', 'task', '1');

        $app->forgetScopedInstances();
        $app->make(RequestIdScope::class)->begin(new RequestId('request-2'), new CorrelationId('corr-2'));
        $app->make(Repository::class)->add(['operation_id' => 'op-2', 'tenant_id' => 'tenant-2']);
        $trusted = new ActorReference('user', 'verified-2');
        $effective = new ActorReference('user', 'effective-2');
        $capturePair = true;
        $app->scoped(AuditContext::class, static function () use (&$capturePair, $trusted, $effective): ?AuditContext {
            return $capturePair ? new AuditContext(actor: $trusted, effectiveActor: $effective) : null;
        });
        $dual = $factory->create('task.updated', 'task', '2')->build();
        self::assertSame($trusted, $dual->actor);
        self::assertSame($effective, $dual->effectiveActor);
        self::assertSame('request-2', $dual->requestId?->value);
        self::assertSame('corr-2', $dual->correlationId?->value);
        self::assertSame('op-2', $dual->operationId);
        self::assertSame('tenant-2', $dual->tenantId);

        $first = $normal->build();
        self::assertSame($actor, $first->actor);
        self::assertNull($first->effectiveActor);
        self::assertSame('request-1', $first->requestId?->value);
        self::assertSame('corr-1', $first->correlationId?->value);
        self::assertSame('op-1', $first->operationId);
        self::assertSame('tenant-1', $first->tenantId);

        $capturePair = false;
        $app->forgetScopedInstances();
        $app->make(RequestIdScope::class)->clear();
        $app->make(PrincipalScope::class)->publish(new PrincipalUser($actor, 'session', 'fixture', 'verified-1'));
        $later = $factory->create('task.updated', 'task', '3')->build();
        self::assertSame($actor, $later->actor);
        self::assertNull($later->effectiveActor);

        $app->forgetScopedInstances();
        $app->make(Repository::class)->add(['operation_id' => ' ', 'tenant_id' => 42]);
        $guest = $factory->create('task.updated', 'task', '3')->build();
        self::assertSame([null, null, null, null, null, null], [
            $guest->actor, $guest->effectiveActor, $guest->requestId, $guest->correlationId, $guest->operationId, $guest->tenantId,
        ]);

        $override = $factory->create('task.updated', 'task', '4', new AuditContext(actor: $trusted, operationId: 'trusted-operation'))
            ->withOperationId(null)->build();
        self::assertSame($trusted, $override->actor);
        self::assertNull($override->operationId);
    }

    public function test_serialized_job_keeps_correlation_without_reusing_web_actor_attribution(): void
    {
        $app = $this->bootHost();
        PackageBindings::register($app, new PackageIdentity('example/task-board'), FoundationTaskPublisher::class);
        $audit = new FoundationAuditRecorder;
        $app->instance(AuditRecorder::class, $audit);
        $connection = FixtureDatabaseQueue::install($app);
        $webContext = new AuditContext(
            actor: new ActorReference('user', 'web-actor'),
            effectiveActor: new ActorReference('user', 'web-effective'),
        );
        $app->scoped(AuditContext::class, static function () use (&$webContext): ?AuditContext {
            return $webContext;
        });
        $app->make(RequestIdScope::class)->begin(new RequestId('web-request'), new CorrelationId('workflow'));
        $app->make(FoundationTaskPublisher::class)->audit->create('task.updated', 'task', '1')->record();
        $connection->push(new FoundationAuditFixtureJob);

        $webContext = null;
        $app->forgetScopedInstances();
        Facade::clearResolvedInstances();
        $app['queue.worker']->process('database', $connection->pop(), new WorkerOptions(maxTries: 1));

        self::assertCount(2, $audit->entries);
        self::assertSame('web-effective', $audit->entries[0]->effectiveActor?->id);
        $job = $audit->entries[1];
        self::assertSame('workflow', $job->correlationId?->value);
        self::assertSame([null, null, null], [$job->requestId, $job->actor, $job->effectiveActor]);
    }

    private function bootHost(): Application
    {
        $app = Application::configure(basePath: getcwd())->withExceptions()->create();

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
        $manifest = tempnam(sys_get_temp_dir(), 'beehive-audit-publisher-');
        try {
            file_put_contents($manifest, json_encode(['name' => $name], JSON_THROW_ON_ERROR));

            return PackageIdentityResolver::fromManifest($manifest);
        } finally {
            unlink($manifest);
        }
    }
}

final readonly class FoundationTaskPublisher
{
    public function __construct(public AuditEntryFactory $audit) {}
}

final readonly class FoundationReportPublisher
{
    public function __construct(public AuditEntryFactory $audit) {}
}

final class FoundationAuditFixtureJob implements ShouldQueue
{
    public function handle(FoundationTaskPublisher $publisher): void
    {
        $publisher->audit->create('task.updated', 'task', '1')->record();
    }
}

final class FoundationAuditRecorder implements AuditRecorder
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public ?RuntimeException $failure = null;

    public function record(AuditEntry $entry): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->entries[] = $entry;
    }
}
