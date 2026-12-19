<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Translation;

use Illuminate\Contracts\Translation\Translator;

final readonly class FoundationMessages
{
    public const string PREFIX = 'platform-foundation::errors.';

    private const string GENERIC = self::PREFIX.'generic';

    public function __construct(private Translator $translator) {}

    /** @return array<string, int|float> */
    public function safeParameters(string $key, array $parameters): array
    {
        $name = match ($key) {
            self::PREFIX.'min' => 'min',
            self::PREFIX.'max' => 'max',
            default => null,
        };
        $value = $name === null ? null : ($parameters[$name] ?? null);

        return is_int($value) || (is_float($value) && is_finite($value)) ? [$name => $value] : [];
    }

    public function render(string $key, array $parameters = []): string
    {
        return $this->renderApproved($key, $this->safeParameters($key, $parameters));
    }

    /** @internal Accept only parameters checked against an approved mapping. */
    public function renderApproved(string $key, array $parameters): string
    {
        $text = $this->translator->get($key, $parameters);
        if (is_string($text) && $text !== '' && $text !== $key) {
            return $text;
        }

        $fallback = $this->translator->get(self::GENERIC);
        if (is_string($fallback) && $fallback !== '' && $fallback !== self::GENERIC) {
            return $fallback;
        }

        return $this->translator->get(self::GENERIC, [], 'en', false);
    }
}
