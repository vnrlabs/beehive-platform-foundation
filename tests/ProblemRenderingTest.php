<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use VnrLabs\Beehive\PlatformContracts\DescribesFailure;
use VnrLabs\Beehive\PlatformContracts\FailureInformation;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationExceptionReporting;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationProblemRendering;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;

final class ProblemRenderingTest extends TestCase
{
    public function test_api_errors_are_localized_safe_and_protocol_correct_and_browser_uses_html(): void
    {
        $app = Application::configure(getcwd())->withExceptions(static function (Exceptions $exceptions): void {
            FoundationExceptionReporting::register($exceptions);
            FoundationProblemRendering::register($exceptions);
        })->create();
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $app['config']->set('app.debug', false);
            $app['translator']->addLines(['errors.forbidden' => 'Accès refusé.'], 'fr', 'platform-foundation');
            foreach (['/api/denied', '/browser'] as $path) {
                $app['router']->get($path, static fn () => abort(403))->middleware(CorrelateRequest::class);
            }
            $app['router']->get('/api/private', static function (): never {
                throw new HttpException(401, 'private diagnostic', headers: ['WWW-Authenticate' => 'Bearer', 'Content-Type' => 'text/html']);
            })->middleware(CorrelateRequest::class);
            $app['router']->get('/api/failure', static function (): never {
                throw new RuntimeException('SELECT unsafe_secret FROM keys');
            })->middleware(CorrelateRequest::class);
            $app->make(ProblemMappingRegistry::class)->register(
                PublishedConflictFixture::class, 409, 'publishing.conflict', 'publishing::errors.conflict',
            );
            $app['translator']->addLines(['errors.conflict' => 'This revision is already published.'], 'en', 'publishing');
            $app['router']->get('/api/domain', static function (): never {
                throw new PublishedConflictFixture('private diagnostic');
            })->middleware(CorrelateRequest::class);
            $kernel = $app->make(Kernel::class);
            $domain = $kernel->handle(Request::create('/api/domain'));
            $this->assertSame(409, $domain->getStatusCode());
            $this->assertSame('This revision is already published.', json_decode($domain->getContent(), flags: JSON_THROW_ON_ERROR)->title);
            $this->assertStringNotContainsString('private diagnostic', $domain->getContent());

            $response = $kernel->handle(Request::create('/api/denied?token=private'));
            $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
            $schema = json_decode(file_get_contents(InstalledVersions::getInstallPath('vnrlabs/platform-contracts').'/schemas/problem-details.v1.json'), flags: JSON_THROW_ON_ERROR);
            $this->assertTrue(new Validator()->validate($body, $schema)->isValid());
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $this->assertSame('access.denied', $body->code);
            $this->assertSame('/api/denied', $body->instance);
            $this->assertSame($body->request_id, $response->headers->get('X-Request-ID'));
            $this->assertSame($body->correlation_id, $response->headers->get('X-Correlation-ID'));
            $this->assertObjectNotHasProperty('errors', $body);

            $app->setLocale('fr');
            $translated = json_decode($kernel->handle(Request::create('/api/denied'))->getContent(), flags: JSON_THROW_ON_ERROR);
            $this->assertSame('Accès refusé.', $translated->title);
            $this->assertSame([$body->code, $body->type, $body->title_key, $body->status], [$translated->code, $translated->type, $translated->title_key, $translated->status]);

            $failure = $kernel->handle(Request::create('/api/failure'));
            $this->assertSame(500, $failure->getStatusCode());
            $this->assertStringNotContainsString('unsafe_secret', $failure->getContent());
            $this->assertObjectNotHasProperty('detail_key', json_decode($failure->getContent(), flags: JSON_THROW_ON_ERROR));
            $auth = $kernel->handle(Request::create('/api/private'));
            $this->assertSame(401, $auth->getStatusCode());
            $this->assertSame('Bearer', $auth->headers->get('WWW-Authenticate'));
            $this->assertSame('application/problem+json', $auth->headers->get('Content-Type'));
            $browser = $kernel->handle(Request::create('/browser', server: ['HTTP_ACCEPT' => 'text/html']));
            $this->assertSame(403, $browser->getStatusCode());
            $this->assertStringContainsString('text/html', $browser->headers->get('Content-Type'));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class PublishedConflictFixture extends RuntimeException implements DescribesFailure
{
    public function failureInformation(): FailureInformation
    {
        return new FailureInformation('publishing.conflict', 'publishing::errors.conflict');
    }
}
