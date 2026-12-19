<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationProblemRendering;

final class BrowserErrorsTest extends TestCase
{
    public function test_browser_errors_and_validation_keep_native_behavior_beside_api_errors(): void
    {
        $app = Application::configure(getcwd())->withExceptions(FoundationProblemRendering::register(...))->create();
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $app['config']->set('session.driver', 'array');
            $app['config']->set('app.debug', false);
            $app['router']->get('/form', static fn () => abort(403));
            $app['router']->post('/form', static function (Request $request) {
                validator($request->all(), ['title' => 'required'], ['title.required' => 'Enter a title.'])->validate();
            })->middleware(StartSession::class);
            $kernel = $app->make(Kernel::class);

            $page = $kernel->handle(Request::create('/form', server: ['HTTP_ACCEPT' => 'text/html']));
            $this->assertSame(403, $page->getStatusCode());
            $this->assertStringContainsString('text/html', $page->headers->get('Content-Type'));

            $validation = $kernel->handle(Request::create('/form', 'POST', ['draft' => 'keep me'], server: [
                'HTTP_ACCEPT' => 'text/html', 'HTTP_REFERER' => 'http://localhost/edit',
            ]));
            $this->assertSame(302, $validation->getStatusCode());
            $this->assertSame('http://localhost/edit', $validation->headers->get('Location'));
            $this->assertSame(['Enter a title.'], $app['session.store']->get('errors')->get('title'));
            $this->assertSame('keep me', $app['session.store']->getOldInput('draft'));

            $api = $kernel->handle(Request::create('/form', 'POST', server: ['HTTP_ACCEPT' => 'application/json']));
            $this->assertSame(422, $api->getStatusCode());
            $this->assertSame('application/problem+json', $api->headers->get('Content-Type'));
            $this->assertSame('validation.required', json_decode($api->getContent(), flags: JSON_THROW_ON_ERROR)->errors->title[0]->code);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
