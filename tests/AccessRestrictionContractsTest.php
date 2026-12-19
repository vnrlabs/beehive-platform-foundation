<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionDecisionHandler;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictionEvaluator;

final class AccessRestrictionContractsTest extends TestCase
{
    public function test_host_selects_and_composes_restriction_contracts_independently(): void
    {
        $app = new Container;
        $user = new GenericUser(['id' => 'fixture']);
        $evaluator = new class implements AccessRestrictionEvaluator
        {
            public function evaluate(Authenticatable $user, string $ability, array $arguments = []): array
            {
                return $ability === 'document.read' && $arguments === ['restricted']
                    ? ['fixture.document.hold' => true, 'fixture.project.review' => true]
                    : [];
            }
        };
        $app->instance(AccessRestrictionEvaluator::class, $evaluator);
        $app->instance(AccessRestrictionDecisionHandler::class, new class implements AccessRestrictionDecisionHandler
        {
            public function decide(Authenticatable $user, string $ability, array $restrictions, array $arguments = []): ?Response
            {
                return null;
            }
        });
        $conditions = $app->make(AccessRestrictionEvaluator::class)->evaluate($user, 'document.read', ['restricted']);
        self::assertSame([], $evaluator->evaluate($user, 'document.read'));
        self::assertSame(['fixture.document.hold' => true, 'fixture.project.review' => true], $conditions);
        self::assertNull($app->make(AccessRestrictionDecisionHandler::class)->decide($user, 'document.read', $conditions, ['restricted']));

        $app->instance(AccessRestrictionDecisionHandler::class, new class implements AccessRestrictionDecisionHandler
        {
            public function decide(Authenticatable $user, string $ability, array $restrictions, array $arguments = []): ?Response
            {
                return isset($restrictions['fixture.document.hold'])
                    ? Response::deny(code: 'fixture.document.held')
                    : null;
            }
        });
        self::assertSame($evaluator, $app->make(AccessRestrictionEvaluator::class));
        $decision = $app->make(AccessRestrictionDecisionHandler::class)->decide($user, 'document.read', $conditions);
        self::assertTrue($decision->denied());
        self::assertSame('fixture.document.held', $decision->code());
    }
}
