<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use VnrLabs\Beehive\PlatformContracts\DescribesFailure;
use VnrLabs\Beehive\PlatformContracts\FieldError;
use VnrLabs\Beehive\PlatformContracts\ProblemDetails;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformFoundation\Translation\FoundationMessages;

final readonly class ExceptionProblemMapper
{
    public function __construct(
        private ProblemMappingRegistry $registry,
        private RequestContext $context,
        private FoundationMessages $messages,
    ) {}

    public function map(Throwable $exception, Request $request): ProblemDetails
    {
        $status = match (true) {
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            $exception instanceof AuthenticationException => 401,
            $exception instanceof AuthorizationException => $exception->status() ?? 403,
            default => null,
        };

        if ($status === 403 && ($restriction = $this->registry->restrictionFor($exception)) !== null) {
            return $this->problem($request, $status, $restriction->code, $restriction->titleKey, detailKey: $restriction->detailKey);
        }

        if ($status !== null) {
            [$code, $key] = match ($status) {
                401 => ['auth.unauthenticated', 'unauthenticated'],
                403 => ['access.denied', 'forbidden'],
                404 => ['resource.not_found', 'not_found'],
                405 => ['http.method_not_allowed', 'method_not_allowed'],
                429 => ['http.too_many_requests', 'too_many_requests'],
                default => $status < 500 ? ['http.error', 'generic'] : ['server.error', 'generic'],
            };

            return $this->problem($request, $status >= 400 && $status <= 599 ? $status : 500, $code, FoundationMessages::PREFIX.$key);
        }

        if ($exception instanceof DescribesFailure && ($mapping = $this->registry->find($exception)) !== null) {
            [$status, $approved, $titleAllowlist, $detailAllowlist] = $mapping;
            try {
                $info = $exception->failureInformation();
                if ($info->code === $approved->code && $info->titleKey === $approved->titleKey) {
                    $detailKey = $info->detailKey === $approved->detailKey ? $approved->detailKey : null;

                    return $this->problem(
                        $request, $status, $approved->code, $approved->titleKey,
                        array_intersect_key($info->titleParameters, $titleAllowlist),
                        $detailKey, $detailKey === null ? [] : array_intersect_key($info->detailParameters, $detailAllowlist),
                    );
                }
            } catch (Throwable) {
                // Malformed public metadata must never displace the safe fallback.
            }
        }

        return $this->problem($request, 500, 'server.error', FoundationMessages::PREFIX.'generic');
    }

    /** @param array<array-key, non-empty-list<FieldError>> $errors */
    public function validation(Request $request, array $errors, int $status = 422): ProblemDetails
    {
        return $this->problem($request, $status, ProblemDetails::VALIDATION_FAILED, FoundationMessages::PREFIX.'validation', errors: $errors);
    }

    private function problem(
        Request $request,
        int $status,
        string $code,
        string $titleKey,
        array $titleParameters = [],
        ?string $detailKey = null,
        array $detailParameters = [],
        array $errors = [],
    ): ProblemDetails {
        return new ProblemDetails(
            $code, $status, $this->messages->renderApproved($titleKey, $titleParameters), $titleKey, $request->getPathInfo(),
            titleParams: $titleParameters,
            detail: $detailKey === null ? null : $this->messages->renderApproved($detailKey, $detailParameters),
            detailKey: $detailKey, detailParams: $detailParameters,
            requestId: $this->context->requestId(), correlationId: $this->context->correlationId(), errors: $errors,
        );
    }
}
