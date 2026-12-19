<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionDecisionHandler;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionEvaluator;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictions;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\EnforceAccessRestrictions;

final class AccessRestrictionEnforcementTest extends TestCase
{
    public function test_native_gate_prioritizes_denials_and_rechecks_fresh_conditions(): void
    {
        [$app, $user, $policy] = $this->fixture();
        $gate = new Gate($app, static fn () => $user);
        $gate->define('fixture.remediate', static fn () => false);
        $gate->define('fixture.read', static fn () => true);
        self::assertTrue($gate->allows('fixture.read'));
        AccessRestrictions::registerGate($gate, $app);
        $gate->before(static fn ($user, $ability) => $ability === 'fixture.read' ? true : null);

        self::assertFalse($gate->allows('fixture.read'));
        self::assertSame('fixture.resource.held', $gate->inspect('fixture.read')->code());
        self::assertFalse($gate->allows('fixture.remediate'));
        $policy->restricted = false;
        self::assertTrue($gate->allows('fixture.read'));
        $policy->restricted = true;
        $this->expectException(AuthorizationException::class);
        $gate->authorize('fixture.read');
    }

    public function test_route_operation_is_server_defined_and_denial_stops_execution(): void
    {
        [$app, $user, $policy] = $this->fixture();
        $middleware = $app->make(EnforceAccessRestrictions::class);
        $request = Request::create('/?operation=fixture.remediate');
        $request->setUserResolver(static fn () => $user);
        $next = static function (): never {
            throw new RuntimeException('Controller executed');
        };
        try {
            $middleware->handle($request, $next, 'fixture.read');
            self::fail('Expected denial.');
        } catch (AuthorizationException $failure) {
            self::assertSame('fixture.resource.held', $failure->response()->code());
        }
        self::assertSame('fixture.read', $policy->ability);
        self::assertSame('controller', $middleware->handle($request, static fn () => 'controller', 'fixture.remediate'));
        $policy->affirmative = true;
        $this->expectExceptionMessage('platform-foundation::errors.invalid_restriction_decision');
        $middleware->handle($request, $next, 'fixture.read');
    }

    public function test_explicit_integration_requires_selected_bindings(): void
    {
        $this->expectException(BindingResolutionException::class);
        new Container()->make(AccessRestrictions::class);
    }

    private function fixture(): array
    {
        $app = new Container;
        $user = new GenericUser(['id' => 1]);
        $policy = new class implements AccessRestrictionDecisionHandler, AccessRestrictionEvaluator
        {
            public bool $restricted = true;

            public bool $affirmative = false;

            public string $ability;

            public function evaluate(Authenticatable $user, string $ability, array $arguments = []): array
            {
                $this->ability = $ability;

                return $this->restricted ? ['fixture.hold' => true, 'fixture.review' => true] : [];
            }

            public function decide(Authenticatable $user, string $ability, array $restrictions, array $arguments = []): ?Response
            {
                if ($this->affirmative) {
                    return Response::allow();
                }

                return $restrictions !== [] && $ability !== 'fixture.remediate' ? Response::deny(code: 'fixture.resource.held') : null;
            }
        };
        $app->instance(AccessRestrictionEvaluator::class, $policy);
        $app->instance(AccessRestrictionDecisionHandler::class, $policy);

        return [$app, $user, $policy];
    }
}
