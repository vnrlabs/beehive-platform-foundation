<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;

final readonly class LaravelPrincipalContext implements PrincipalContext
{
    public function __construct(private PrincipalScope $scope) {}

    public function principal(): ?PrincipalUser
    {
        return $this->scope->principal();
    }
}
