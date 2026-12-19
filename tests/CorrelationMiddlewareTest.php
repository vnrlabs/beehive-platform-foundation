<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;

final class CorrelationMiddlewareTest extends TestCase
{
    public function test_trust_generation_and_cleanup_on_success_and_error(): void
    {
        $observed = null;
        $app = Application::configure(getcwd())->withExceptions(function (Exceptions $exceptions) use (&$observed): void {
            $exceptions->render(function (DomainException $error, Request $request) use (&$observed) {
                $context = app(RequestContext::class);
                $observed = [$context->requestId()->value, $context->correlationId()->value];

                return response('Fixture error', 422);
            });
        })->create();

        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $app['config']->set('platform-foundation.trusted_upstreams', ['192.0.2.0/24']);
            $app['router']->get('/check', static function (RequestContext $context) {
                return response()->json([$context->requestId()->value, $context->correlationId()->value]);
            })->middleware(CorrelateRequest::class);
            $app['router']->get('/error', static function () {
                throw new DomainException('Fixture error');
            })->middleware(CorrelateRequest::class);
            $kernel = $app->make(Kernel::class);
            $ids = [];

            foreach ([
                ['192.0.2.1', [], null],
                ['192.0.2.1', [], null],
                ['192.0.2.1', ['C1'], 'C1'],
                ['192.0.2.1', ['C1'], 'C1'],
                ['198.51.100.1', ['C1'], null],
                ['192.0.2.1', ['C1,C2'], null],
                ['192.0.2.1', ['C1', 'C2'], null],
                ['192.0.2.1', [str_repeat('a', 129)], null],
            ] as [$peer, $values, $expected]) {
                $request = Request::create('/check', server: ['REMOTE_ADDR' => $peer, 'HTTP_X_REQUEST_ID' => 'caller-id']);
                $request->headers->set('X-Correlation-ID', $values);
                $response = $kernel->handle($request);
                $this->assertSame(200, $response->getStatusCode());
                $local = $response->headers->get('X-Request-ID');
                $correlation = $response->headers->get('X-Correlation-ID');
                $this->assertTrue(Str::isUuid($local));
                $this->assertSame([$local, $correlation], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
                $expected === null ? $this->assertTrue(Str::isUuid($correlation)) : $this->assertSame($expected, $correlation);
                $ids[] = $local;
            }

            $this->assertCount(count($ids), array_unique($ids));
            $response = $kernel->handle(Request::create('/error'));
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame($observed, [$response->headers->get('X-Request-ID'), $response->headers->get('X-Correlation-ID')]);
            $this->assertNull($app->make(RequestContext::class)->requestId());
            $this->assertNull($app->make(RequestContext::class)->correlationId());
            $next = $kernel->handle(Request::create('/check'));
            $this->assertNotSame($observed[1], $next->headers->get('X-Correlation-ID'));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
