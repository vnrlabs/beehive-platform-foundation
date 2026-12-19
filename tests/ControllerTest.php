<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller;

final class ControllerTest extends TestCase
{
    public function test_native_routes_and_middleware_work_with_the_shared_controller(): void
    {
        $app = Application::configure(getcwd())->withExceptions()->create();

        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $app['router']->get('/page', [FixtureController::class, 'page']);
            $app['router']->get('/api/items', [FixtureController::class, 'items']);
            $app['router']->get('/private', [FixtureController::class, 'page'])->middleware(DenyFixtureRequest::class);
            $kernel = $app->make(Kernel::class);

            $this->assertInstanceOf(Illuminate\Routing\Controller::class, new FixtureController);
            $this->assertSame('fixture page', $kernel->handle(Request::create('/page'))->getContent());
            $this->assertSame(['items' => []], json_decode($kernel->handle(Request::create('/api/items'))->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame(403, $kernel->handle(Request::create('/private'))->getStatusCode());
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class FixtureController extends Controller
{
    public function page(): Response
    {
        return new Response('fixture page');
    }

    public function items(): JsonResponse
    {
        return new JsonResponse(['items' => []]);
    }
}

final class DenyFixtureRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        return new Response('', 403);
    }
}
