<?php

/**
 * This file is part of milpa/telemetry — opt-in correlation and tracing for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/telemetry
 */

declare(strict_types=1);

namespace Milpa\Telemetry;

/**
 * Recursively redacts credentials, tokens, cookies, and secret keys from telemetry attribute bags
 * before any span reaches a log sink or OTLP exporter.
 */
final readonly class SensitiveDataRedactor
{
    public const string MASK = '[REDACTED]';

    /** @var list<string> */
    private const DEFAULT_FRAGMENTS = [
        'authorization',
        'cookie',
        'token',
        'secret',
        'password',
        'passwd',
        'api_key',
        'apikey',
        'api-key',
        'credential',
        'private_key',
        'private-key',
        'bearer',
        'jwt',
        'session',
    ];

    /**
     * @param list<string> $extraFragments additional case-insensitive key substrings to redact
     */
    public function __construct(
        private array $extraFragments = [],
    ) {
    }

    /**
     * Returns a sanitized copy of `$attributes` with sensitive keys replaced by {@see self::MASK}.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    public function redact(array $attributes): array
    {
        $sanitized = [];
        foreach ($attributes as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $sanitized[$key] = self::MASK;

                continue;
            }

            if (\is_array($value)) {
                $sanitized[$key] = $this->redactNested($value);

                continue;
            }

            if (\is_string($value) && $this->looksLikeBearerOrSecret($value)) {
                $sanitized[$key] = self::MASK;

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /**
     * Whether `$key` matches any built-in or configured sensitive key fragment.
     */
    public function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (array_merge(self::DEFAULT_FRAGMENTS, $this->extraFragments) as $fragment) {
            if ($fragment !== '' && str_contains($lower, strtolower($fragment))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed, mixed> $nested
     *
     * @return array<mixed, mixed>
     */
    private function redactNested(array $nested): array
    {
        $out = [];
        foreach ($nested as $k => $v) {
            if (\is_string($k) && $this->isSensitiveKey($k)) {
                $out[$k] = self::MASK;
            } elseif (\is_array($v)) {
                $out[$k] = $this->redactNested($v);
            } elseif (\is_string($v) && $this->looksLikeBearerOrSecret($v)) {
                $out[$k] = self::MASK;
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function looksLikeBearerOrSecret(string $value): bool
    {
        return (bool) preg_match('/^\s*Bearer\s+\S+/i', $value);
    }
}
