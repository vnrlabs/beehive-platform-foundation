<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use VnrLabs\Beehive\PlatformContracts\DescribesFailure;
use VnrLabs\Beehive\PlatformContracts\FailureInformation;

final class ProblemMappingRegistry
{
    private array $mappings = [];

    /** @var array<string, FailureInformation> */
    private array $restrictions = [];

    public function registerRestriction(string $code, string $titleKey, ?string $detailKey = null): void
    {
        if (isset($this->restrictions[$code])) {
            throw new LogicException('platform-foundation::errors.duplicate_problem_mapping');
        }

        $this->restrictions[$code] = new FailureInformation($code, $titleKey, detailKey: $detailKey);
    }

    public function restrictionFor(Throwable $exception): ?FailureInformation
    {
        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 403) {
            $exception = $exception->getPrevious();
        }
        if (! $exception instanceof AuthorizationException || ($exception->status() ?? 403) !== 403) {
            return null;
        }

        $reason = $exception->response()?->code();

        return is_string($reason) ? ($this->restrictions[$reason] ?? null) : null;
    }

    /** @param list<string> $titleParameters @param list<string> $detailParameters */
    public function register(
        string $exceptionClass,
        int $status,
        string $code,
        string $titleKey,
        array $titleParameters = [],
        ?string $detailKey = null,
        array $detailParameters = [],
    ): void {
        if (! is_a($exceptionClass, Throwable::class, true) || ! is_a($exceptionClass, DescribesFailure::class, true)
            || $status < 400 || $status >= 500 || ($detailKey === null && $detailParameters !== [])) {
            throw new InvalidArgumentException('platform-foundation::errors.invalid_problem_mapping');
        }

        $info = new FailureInformation($code, $titleKey, detailKey: $detailKey);
        if (isset($this->mappings[$exceptionClass])) {
            throw new LogicException('platform-foundation::errors.duplicate_problem_mapping');
        }

        $this->mappings[$exceptionClass] = [$status, $info, array_fill_keys($titleParameters, true), array_fill_keys($detailParameters, true)];
    }

    /** @internal */
    public function find(Throwable $exception): ?array
    {
        return $this->mappings[$exception::class] ?? null;
    }
}
