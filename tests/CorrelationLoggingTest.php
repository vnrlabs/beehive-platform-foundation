<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelatedLogger;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

final class CorrelationLoggingTest extends TestCase
{
    public function test_native_and_alternate_loggers_receive_authoritative_ids_with_exception_context(): void
    {
        $app = Application::configure(getcwd())->withExceptions(static function (Exceptions $exceptions): void {
            $exceptions->context(static fn (Throwable $error): array => app(CorrelationLogContext::class)->identifiers($error));
        })->create();
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $path = tempnam(sys_get_temp_dir(), 'foundation-log');
            $app['config']->set('logging.default', 'single');
            $app['config']->set('logging.channels.single', ['driver' => 'single', 'path' => $path]);
            $hostLogger = logger();
            $sink = new class extends AbstractLogger
            {
                public array $records = [];

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    $this->records[(string) $message] = $context;
                }
            };
            $alternate = new CorrelatedLogger($sink, $app->make(CorrelationLogContext::class));
            $app['router']->get('/report', function () use ($app, $alternate) {
                logger()->info('native request');
                $alternate->info('alternate request', ['request_id' => 'forged']);
                $app->make(ExceptionHandler::class)->report(new RuntimeException('fixture report'));

                return response('');
            })->middleware(CorrelateRequest::class);

            $response = $app->make(Kernel::class)->handle(Request::create('/report', server: [
                'HTTP_AUTHORIZATION' => 'secret-header',
            ]));
            $expected = [
                'request_id' => $response->headers->get('X-Request-ID'),
                'correlation_id' => $response->headers->get('X-Correlation-ID'),
            ];
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($expected, $sink->records['alternate request']);
            $this->assertSame($hostLogger, logger());
            $alternate->info('unscoped', ['correlation_id' => 'stale']);
            $this->assertSame([], $sink->records['unscoped']);
            $contents = file_get_contents($path);
            $this->assertStringContainsString('native request', $contents);
            $this->assertStringContainsString('fixture report', $contents);
            $this->assertStringContainsString(json_encode($expected, JSON_THROW_ON_ERROR), $contents);
            $this->assertStringNotContainsString('secret-header', $contents);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
