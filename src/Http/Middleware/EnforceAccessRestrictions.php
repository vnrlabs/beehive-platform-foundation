<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use LogicException;
use VnrLabs\Beehive\PlatformFoundation\Authorization\AccessRestrictions;

final readonly class EnforceAccessRestrictions
{
    public function __construct(private AccessRestrictions $restrictions) {}

    public function handle(Request $request, Closure $next, string $operation = ''): mixed
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            throw new AuthenticationException;
        }
        if (trim($operation) === '') {
            throw new LogicException('platform-foundation::errors.restriction_operation_required');
        }

        $this->restrictions->decide($user, $operation)?->authorize();

        return $next($request);
    }
}
