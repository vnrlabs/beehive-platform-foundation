<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;

interface AccessRestrictionEvaluator
{
    /** @return array<string, mixed> Matched namespaced conditions and their safe values. */
    public function evaluate(Authenticatable $user, string $ability, array $arguments = []): array;
}
