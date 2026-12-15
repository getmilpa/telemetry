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
 * Immutable completed telemetry span ready for PSR-3 logging, in-memory assertions, or OTLP export.
 */
final readonly class SpanRecord
{
    /**
     * @param array<string, mixed> $attributes already-redacted span attributes
     */
    public function __construct(
        public string $name,
        public string $kind,
        public string $traceId,
        public string $spanId,
        public ?string $parentSpanId,
        public string $correlationId,
        public int $startUnixNano,
        public int $endUnixNano,
        public float $durationMs,
        public string $status,
        public array $attributes = [],
        public ?string $errorClass = null,
    ) {
    }

    /**
     * Serializes this span into an OTLP/JSON span structure.
     *
     * @return array<string, mixed>
     */
    public function toOtlpArray(): array
    {
        $otlpAttributes = [
            ['key' => 'correlation.id', 'value' => ['stringValue' => $this->correlationId]],
        ];

        foreach ($this->attributes as $key => $value) {
            $otlpAttributes[] = [
                'key' => $key,
                'value' => self::otlpAnyValue($value),
            ];
        }

        $span = [
            'traceId' => $this->traceId,
            'spanId' => $this->spanId,
            'name' => $this->name,
            'kind' => $this->kind === 'server' ? 2 : 1,
            'startTimeUnixNano' => (string) $this->startUnixNano,
            'endTimeUnixNano' => (string) $this->endUnixNano,
            'attributes' => $otlpAttributes,
            'status' => [
                'code' => $this->status === 'error' ? 2 : 1,
            ],
        ];

        if ($this->parentSpanId !== null) {
            $span['parentSpanId'] = $this->parentSpanId;
        }

        if ($this->errorClass !== null) {
            $span['status']['message'] = $this->errorClass;
        }

        return $span;
    }

    /**
     * @return array<string, mixed>
     */
    private static function otlpAnyValue(mixed $value): array
    {
        return match (true) {
            \is_bool($value) => ['boolValue' => $value],
            \is_int($value) => ['intValue' => (string) $value],
            \is_float($value) => ['doubleValue' => $value],
            \is_string($value) => ['stringValue' => $value],
            default => ['stringValue' => json_encode($value) ?: get_debug_type($value)],
        };
    }
}
