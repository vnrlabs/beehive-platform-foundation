<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationExceptionReporting;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;

final class ExceptionReportingTest extends TestCase
{
    public function test_native_handler_reports_unexpected_failures_once_with_scoped_context(): void
    {
        $reports = [];
        $app = Application::configure(getcwd())->withExceptions(function (Exceptions $exceptions) use (&$reports): void {
            FoundationExceptionReporting::register($exceptions);
            $exceptions->report(static function (RuntimeException $exception) use (&$reports): void {
                $handler = app(ExceptionHandler::class);
                $reports[] = [$exception->getMessage(), $handler->buildContextForException($exception)];
            });
        })->withCommands([FailingFoundationCommand::class])->create();

        try {
            $console = $app->make(ConsoleKernel::class);
            $console->bootstrap();
            $handler = $app->make(ExceptionHandler::class);
            $this->assertSame(Handler::class, $handler::class);

            $failure = new RuntimeException('unexpected fixture');
            $app['router']->get('/failure', function () use ($handler, $failure) {
                $handler->report($failure);
                throw $failure;
            })->middleware(CorrelateRequest::class);
            $app['router']->get('/expected', static function (): never {
                abort(404);
            })->middleware(CorrelateRequest::class);
            $kernel = $app->make(Kernel::class);

            $response = $kernel->handle(Request::create('/failure', server: ['HTTP_AUTHORIZATION' => 'private']));
            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame(404, $kernel->handle(Request::create('/expected'))->getStatusCode());
            $this->assertSame([['unexpected fixture', [
                'request_id' => $response->headers->get('X-Request-ID'),
                'correlation_id' => $response->headers->get('X-Correlation-ID'),
            ]]], $reports);
            $this->assertNull($app->make(RequestContext::class)->correlationId());
            $this->assertSame(1, $console->handle(new ArrayInput(['command' => 'fixture:failure']), new BufferedOutput));
            $this->assertSame(['command failure', []], $reports[1]);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class FailingFoundationCommand extends Command
{
    protected $signature = 'fixture:failure';

    public function handle(): never
    {
        throw new RuntimeException('command failure');
    }
}
