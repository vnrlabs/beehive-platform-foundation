<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\WorkerOptions;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformContracts\RequestId;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;
use VnrLabs\Beehive\PlatformFoundation\Telemetry\OpenTelemetryCorrelation;

require_once __DIR__.'/FixtureDatabaseQueue.php';

final class QueueCorrelationTest extends TestCase
{
    public function test_serialized_jobs_retry_and_dispatch_related_work_without_leaks(): void
    {
        $app = Application::configure(getcwd())->withExceptions()->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $connection = FixtureDatabaseQueue::install($app);

            $log = tempnam(sys_get_temp_dir(), 'queue-correlation');
            $app['config']->set('logging.default', 'single');
            $app['config']->set('logging.channels.single', ['driver' => 'single', 'path' => $log]);
            $exporter = new InMemoryExporter;
            $tracer = TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($exporter))->build()->getTracer('queue.fixture');
            $app->instance('fixture.queue.tracer', $tracer);
            $context = $app->make(Repository::class);
            $context->add('host', 'retained');
            $app->make(RequestIdScope::class)->run(new RequestId('A1'), new CorrelationId('C1'), function () use ($connection): void {
                $connection->push(new CorrelationFixtureJob('parent'));
            });
            $app->make(PrincipalScope::class)->publish(new PrincipalUser(new ActorReference('user', '42'), 'session', 'local', '42'));
            $worker = $app['queue.worker'];
            $options = new WorkerOptions(maxTries: 2);
            try {
                $worker->process('database', $connection->pop(), $options);
                $this->fail('The first attempt must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('fixture retry', $exception->getMessage());
                $this->assertSame(['correlation_id' => 'C1'], $app->make(CorrelationLogContext::class)->identifiers($exception));
            }
            $reader = $app->make(RequestContext::class);
            $this->assertNull($reader->correlationId());
            $this->assertSame('retained', $context->get('host'));

            $worker->process('database', $connection->pop(), $options);
            $worker->process('database', $connection->pop(), $options);
            $connection->push(new CorrelationFixtureJob('unrelated'));
            $worker->process('database', $connection->pop(), $options);

            $this->assertSame([
                ['parent', null, 'C1', null],
                ['parent', null, 'C1', null],
                ['child', null, 'C1', null],
                ['unrelated', null, null, null],
            ], CorrelationFixtureJob::$seen);
            $this->assertNull($reader->requestId());
            $this->assertNull($reader->correlationId());
            $this->assertSame('retained', $context->get('host'));
            $attributes = array_map(static fn ($span): array => $span->getAttributes()->toArray(), $exporter->getSpans());
            $this->assertSame([['correlation_id' => 'C1'], ['correlation_id' => 'C1'], ['correlation_id' => 'C1'], []], $attributes);
            $records = file_get_contents($log);
            $this->assertStringContainsString('"correlation_id":"C1"', $records);
            $this->assertStringNotContainsString('"request_id"', $records);
            $this->assertStringNotContainsString('"correlation_id"', substr($records, strpos($records, 'job unrelated')));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class CorrelationFixtureJob implements ShouldQueue
{
    public static array $seen = [];

    public function __construct(public string $label) {}

    public function handle(RequestContext $context): void
    {
        $span = app('fixture.queue.tracer')->spanBuilder($this->label)->startSpan();
        app(OpenTelemetryCorrelation::class)->enrichSpan($span);
        $span->end();
        logger()->info('job '.$this->label);
        self::$seen[] = [$this->label, $context->requestId()?->value, $context->correlationId()?->value, app(PrincipalContext::class)->principal()];
        if ($this->label === 'parent') {
            if (count(self::$seen) === 1) {
                throw new RuntimeException('fixture retry');
            }

            app('queue')->connection('database')->push(new self('child'));
        }
    }
}
