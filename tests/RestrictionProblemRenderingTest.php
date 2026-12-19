<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionDecisionHandler;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionEvaluator;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictions;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationProblemRendering;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\EnforceAccessRestrictions;

final class RestrictionProblemRenderingTest extends TestCase
{
    public function test_native_handler_preserves_registered_reasons_for_gate_and_middleware(): void
    {
        $app = Application::configure(getcwd())->withExceptions(static function (Exceptions $exceptions): void {
            FoundationProblemRendering::register($exceptions, static fn (Request $request): bool => $request->is('service/*'));
            $exceptions->render(static function (Throwable $exception) {
                $reason = app(ProblemMappingRegistry::class)->restrictionFor($exception);

                return $reason === null ? null : response($reason->code, 403);
            });
        })->create();
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
            $user = new GenericUser(['id' => 1]);
            $policy = new class implements AccessRestrictionDecisionHandler, AccessRestrictionEvaluator
            {
                public function evaluate(Authenticatable $user, string $ability, array $arguments = []): array
                {
                    return ['fixture.hold' => true];
                }

                public function decide(Authenticatable $user, string $ability, array $restrictions, array $arguments = []): ?Response
                {
                    return match ($ability) {
                        'fixture.read' => Response::deny('private diagnostic', 'fixture.resource.held'),
                        'fixture.unknown' => Response::deny('private diagnostic', 'unknown reason'),
                        default => null,
                    };
                }
            };
            $app->instance(AccessRestrictionEvaluator::class, $policy);
            $app->instance(AccessRestrictionDecisionHandler::class, $policy);
            $gate = $app->make(Gate::class)->forUser($user);
            AccessRestrictions::registerGate($gate, $app);
            $app->make(ProblemMappingRegistry::class)->registerRestriction('fixture.resource.held', 'fixture::errors.held');
            $app['translator']->addLines(['errors.held' => 'Resource held for review.'], 'en', 'fixture');
            foreach (['/service/gate' => 'fixture.read', '/service/unknown' => 'fixture.unknown', '/service/ordinary' => 'fixture.other', '/browser' => 'fixture.read'] as $path => $ability) {
                $app['router']->get($path, static fn () => $gate->authorize($ability))->middleware(CorrelateRequest::class);
            }
            $app['auth']->guard()->setUser($user);
            $app['router']->get('/service/middleware', static fn () => 'unexpected')->middleware([
                CorrelateRequest::class,
                EnforceAccessRestrictions::class.':fixture.read',
            ]);
            $kernel = $app->make(Kernel::class);
            foreach (['/service/gate', '/service/middleware', '/service/unknown', '/service/ordinary'] as $path) {
                $response = $kernel->handle(Request::create($path));
                self::assertSame(403, $response->getStatusCode());
                $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
                if (in_array($path, ['/service/gate', '/service/middleware'], true)) {
                    self::assertSame('fixture.resource.held', $body->code);
                    self::assertSame('Resource held for review.', $body->title);
                } else {
                    self::assertSame('access.denied', $body->code);
                }
                self::assertNotEmpty($body->request_id);
                self::assertNotEmpty($body->correlation_id);
                self::assertStringNotContainsString('private diagnostic', $response->getContent());
            }
            self::assertSame('fixture.resource.held', $kernel->handle(Request::create('/browser'))->getContent());
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
