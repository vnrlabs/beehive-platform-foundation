<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Exceptions;

use Closure;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;

final class FoundationProblemRendering
{
    /** @param (Closure(Request): bool)|null $isApi */
    public static function register(Exceptions $exceptions, ?Closure $isApi = null): void
    {
        $isApi ??= static fn (Request $request): bool => $request->is('api', 'api/*') || $request->expectsJson();

        $exceptions->render(static function (Throwable $exception, Request $request) use ($isApi): ?JsonResponse {
            if (! $isApi($request)) {
                return null;
            }

            $problem = $exception instanceof ValidationException
                ? app(ValidationProblemMapper::class)->map($exception, $request)
                : app(ExceptionProblemMapper::class)->map($exception, $request);
            $headers = $exception instanceof HttpExceptionInterface ? array_filter(
                $exception->getHeaders(),
                static fn (string $name): bool => in_array(strtolower($name), [
                    'allow', 'content-range', 'proxy-authenticate', 'retry-after', 'www-authenticate',
                ], true),
                ARRAY_FILTER_USE_KEY,
            ) : [];
            $headers['Content-Type'] = 'application/problem+json';
            if ($problem->requestId !== null) {
                $headers[CorrelateRequest::REQUEST_HEADER] = $problem->requestId->value;
            }
            if ($problem->correlationId !== null) {
                $headers[CorrelateRequest::CORRELATION_HEADER] = $problem->correlationId->value;
            }

            return new JsonResponse($problem, $problem->status, $headers);
        });
    }
}
