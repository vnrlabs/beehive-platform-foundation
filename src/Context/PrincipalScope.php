<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Context;

use VnrLabs\Beehive\PlatformContracts\PrincipalUser;

/** Integration API for trusted authentication adapters. */
final class PrincipalScope
{
    private ?PrincipalUser $principal = null;

    public function principal(): ?PrincipalUser
    {
        return $this->principal;
    }

    public function publish(PrincipalUser $principal): void
    {
        $this->principal = $principal;
    }

    public function clear(): void
    {
        $this->principal = null;
    }
}
