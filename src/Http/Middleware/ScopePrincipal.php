<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use VnrLabs\Beehive\PlatformFoundation\Context\PrincipalScope;

final readonly class ScopePrincipal
{
    public function __construct(private PrincipalScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->scope->clear();

        try {
            return $next($request);
        } finally {
            $this->scope->clear();
        }
    }
}
