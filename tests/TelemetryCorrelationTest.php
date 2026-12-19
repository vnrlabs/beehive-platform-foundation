<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\WorkerOptions;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as SpanExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;
use VnrLabs\Beehive\PlatformFoundation\Telemetry\OpenTelemetryCorrelation;

require_once __DIR__.'/FixtureDatabaseQueue.php';

final class TelemetryCorrelationTest extends TestCase
{
    public function test_host_sdk_exports_inbound_and_background_scope_attributes(): void
    {
        $app = Application::configure(getcwd())->withExceptions()->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            $app['config']->set('platform-foundation.trusted_upstreams', ['192.0.2.1']);
            $queue = FixtureDatabaseQueue::install($app);
            $logPath = storage_path('logs/fixture-telemetry.log');
            $app['config']->set('logging.default', 'single');
            $app['config']->set('logging.channels.single', ['driver' => 'single', 'path' => $logPath]);
            $spans = new SpanExporter;
            $logs = new LogExporter;
            $tracer = TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($spans))->build()->getTracer('fixture');
            $logger = LoggerProvider::builder()->addLogRecordProcessor(new SimpleLogRecordProcessor($logs))->build()->getLogger('fixture');
            $bridge = $app->make(OpenTelemetryCorrelation::class);
            $observe = static function (string $name) use ($tracer, $logger, $bridge): void {
                $span = $tracer->spanBuilder($name)->startSpan();
                $bridge->enrichSpan($span);
                $log = (new LogRecord)->setBody($name);
                $bridge->enrichLog($log);
                $logger->emit($log);
                $span->end();
                logger()->info($name);
            };
            $app->instance('fixture.telemetry.record', $observe);
            $request = static fn (string $id) => Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_CORRELATION_ID' => $id]);
            $middleware = $app->make(CorrelateRequest::class);
            $a = $middleware->handle($request('C1'), function () use ($observe) {
                $observe('A server');

                return response('');
            });
            $b = $middleware->handle($request('C1'), function () use ($observe, $queue) {
                $observe('B server');
                $queue->push(new TelemetryFixtureJob('B worker'));

                return response('');
            });
            $app['queue.worker']->process('database', $queue->pop(), new WorkerOptions);
            $queue->push(new TelemetryFixtureJob('unrelated worker'));
            $app['queue.worker']->process('database', $queue->pop(), new WorkerOptions);

            $aId = $a->headers->get('X-Request-ID');
            $bId = $b->headers->get('X-Request-ID');
            $this->assertSame('C1', $a->headers->get('X-Correlation-ID'));
            $this->assertSame('C1', $b->headers->get('X-Correlation-ID'));
            $this->assertNotSame($aId, $bId);
            $nativeRecords = [];
            foreach (file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (preg_match('/\.INFO: ([A-Za-z ]+?)(?:\s+(\{.*\}))?\s*$/', $line, $match)) {
                    $nativeRecords[$match[1]] = isset($match[2])
                        ? json_decode($match[2], true, flags: JSON_THROW_ON_ERROR)
                        : [];
                }
            }
            $this->assertSame([
                'A server' => ['request_id' => $aId, 'correlation_id' => 'C1'],
                'B server' => ['request_id' => $bId, 'correlation_id' => 'C1'],
                'B worker' => ['correlation_id' => 'C1'],
                'unrelated worker' => [],
            ], $nativeRecords);
            foreach ($spans->getSpans() as $index => $span) {
                $expected = [
                    ['request_id' => $aId, 'correlation_id' => 'C1'],
                    ['request_id' => $bId, 'correlation_id' => 'C1'],
                    ['correlation_id' => 'C1'],
                    [],
                ][$index];
                $this->assertSame($expected, $span->getAttributes()->toArray());
                $this->assertSame($expected, $logs->getStorage()[$index]->getAttributes()->toArray());
                $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $span->getTraceId());
                $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $span->getSpanId());
            }
            $this->assertCount(4, $spans->getSpans());
            $this->assertCount(4, $logs->getStorage());
            $this->assertCount(4, array_unique(array_map(static fn ($span): string => $span->getSpanId(), $spans->getSpans())));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class TelemetryFixtureJob implements ShouldQueue
{
    public function __construct(private readonly string $name) {}

    public function handle(): void
    {
        app('fixture.telemetry.record')($this->name);
    }
}
