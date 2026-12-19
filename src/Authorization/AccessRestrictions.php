<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Authorization;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use LogicException;

final readonly class AccessRestrictions
{
    public function __construct(
        private AccessRestrictionEvaluator $evaluator,
        private AccessRestrictionDecisionHandler $handler,
    ) {}

    /** Register before any callback that can grant access. */
    public static function registerGate(Gate $gate, Container $app): void
    {
        $gate->before(static fn (Authenticatable $user, string $ability, array $arguments): ?Response => $app->make(self::class)->decide($user, $ability, $arguments));
    }

    public function decide(Authenticatable $user, string $ability, array $arguments = []): ?Response
    {
        $conditions = $this->evaluator->evaluate($user, $ability, $arguments);
        $decision = $this->handler->decide($user, $ability, $conditions, $arguments);

        if ($decision?->allowed()) {
            throw new LogicException('platform-foundation::errors.invalid_restriction_decision');
        }

        return $decision;
    }
}
