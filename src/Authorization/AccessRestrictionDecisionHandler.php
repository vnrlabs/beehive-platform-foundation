<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Authorization;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

interface AccessRestrictionDecisionHandler
{
    /** Return a native denial with a safe reason code, or null to abstain. */
    public function decide(Authenticatable $user, string $ability, array $restrictions, array $arguments = []): ?Response;
}
