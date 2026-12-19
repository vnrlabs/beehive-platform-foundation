<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Exceptions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use VnrLabs\Beehive\PlatformContracts\FieldError;
use VnrLabs\Beehive\PlatformContracts\ProblemDetails;
use VnrLabs\Beehive\PlatformFoundation\Translation\FoundationMessages;

final readonly class ValidationProblemMapper
{
    public function __construct(
        private ExceptionProblemMapper $problems,
        private FoundationMessages $messages,
        private Repository $config,
    ) {}

    public function map(ValidationException $exception, Request $request): ProblemDetails
    {
        $errors = [];
        $failed = $exception->validator->failed();

        // Laravel's messages supply field paths and multiplicity, never public text.
        foreach ($exception->errors() as $field => $messages) {
            foreach ($failed[$field] ?? [] as $rule => $arguments) {
                $errors[$field][] = $this->fieldError($rule, $arguments);
            }

            $unmapped = count($messages) - count($errors[$field] ?? []);
            for ($i = 0; $i < $unmapped; $i++) {
                $errors[$field][] = $this->fieldError(null);
            }
        }

        return $this->problems->validation($request, $errors ?: ['_request' => [$this->fieldError(null)]], $exception->status);
    }

    private function fieldError(?string $rule, array $arguments = []): FieldError
    {
        $key = match ($rule) {
            'Required', 'Email', 'Min', 'Max' => strtolower($rule),
            default => 'invalid',
        };
        $code = 'validation.'.$key;
        $translation = FoundationMessages::PREFIX.$key;
        $mapping = $this->config->get('platform-foundation.validation_rule_mappings', [])[$rule] ?? null;
        if ($key === 'invalid' && is_array($mapping) && isset($mapping['code'], $mapping['key'])) {
            $code = $mapping['code'];
            $translation = $mapping['key'];
        }

        $parameters = [];
        $limit = $arguments[0] ?? null;
        if (in_array($key, ['min', 'max'], true) && is_numeric($limit)) {
            $parameters = $this->messages->safeParameters($translation, [$key => $limit + 0]);
        }

        return new FieldError($code, $this->messages->renderApproved($translation, $parameters), $translation, $parameters);
    }
}
