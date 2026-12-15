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
 * Immutable W3C trace and correlation identity carried across one HTTP request or operation tree.
 */
final readonly class TelemetryContext
{
    private const TRACEPARENT_PATTERN = '/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/';
    private const CORRELATION_PATTERN = '/^[A-Za-z0-9._-]{1,128}$/';

    public function __construct(
        public string $traceId,
        public string $spanId,
        public string $correlationId,
        public ?string $parentSpanId = null,
    ) {
    }

    /**
     * Generates a fresh root context with random W3C trace/span IDs.
     */
    public static function fresh(?string $correlationId = null): self
    {
        $traceId = bin2hex(random_bytes(16));
        $spanId = bin2hex(random_bytes(8));
        $safeCorrelation = ($correlationId !== null && preg_match(self::CORRELATION_PATTERN, $correlationId) === 1)
            ? $correlationId
            : $traceId;

        return new self($traceId, $spanId, $safeCorrelation, null);
    }

    /**
     * Derives a request context from inbound HTTP headers (`traceparent`, `X-Correlation-Id`, `X-Request-Id`),
     * rejecting malformed or injection-prone values safely by generating fresh IDs.
     *
     * @param array<string, string> $headers header map (matched case-insensitively)
     */
    public static function fromHeaders(array $headers): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = trim($value);
        }

        $traceId = null;
        $parentSpanId = null;
        $traceparent = $normalized['traceparent'] ?? '';
        if ($traceparent !== '' && preg_match(self::TRACEPARENT_PATTERN, strtolower($traceparent), $m) === 1) {
            if ($m[1] !== str_repeat('0', 32) && $m[2] !== str_repeat('0', 16)) {
                $traceId = $m[1];
                $parentSpanId = $m[2];
            }
        }

        $traceId ??= bin2hex(random_bytes(16));
        $spanId = bin2hex(random_bytes(8));

        $rawCorrelation = $normalized['x-correlation-id'] ?? ($normalized['x-request-id'] ?? '');
        $correlationId = preg_match(self::CORRELATION_PATTERN, $rawCorrelation) === 1
            ? $rawCorrelation
            : $traceId;

        return new self($traceId, $spanId, $correlationId, $parentSpanId);
    }

    /**
     * Creates a child span context inheriting this context's `traceId` and `correlationId`.
     */
    public function childSpan(): self
    {
        return new self(
            traceId: $this->traceId,
            spanId: bin2hex(random_bytes(8)),
            correlationId: $this->correlationId,
            parentSpanId: $this->spanId,
        );
    }

    /**
     * Formats this context as a W3C `traceparent` header value.
     */
    public function toTraceparent(): string
    {
        return '00-' . $this->traceId . '-' . $this->spanId . '-01';
    }
}
