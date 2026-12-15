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

namespace Milpa\Telemetry\Exporters;

use Milpa\Telemetry\SpanExporterInterface;
use Milpa\Telemetry\SpanRecord;
use Psr\Log\LoggerInterface;

/**
 * Structured PSR-3 {@see LoggerInterface} exporter emitting one correlated log record per span.
 */
final readonly class PsrLogSpanExporter implements SpanExporterInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private bool $enabled = true,
    ) {
    }

    /**
     * Logs `$span` to PSR-3 when enabled; zero calls when disabled.
     */
    public function export(SpanRecord $span): void
    {
        if (!$this->enabled) {
            return;
        }

        $context = [
            'span' => $span->name,
            'kind' => $span->kind,
            'trace_id' => $span->traceId,
            'span_id' => $span->spanId,
            'parent_span_id' => $span->parentSpanId,
            'correlation_id' => $span->correlationId,
            'duration_ms' => round($span->durationMs, 3),
            'status' => $span->status,
            'attributes' => $span->attributes,
        ];

        if ($span->errorClass !== null) {
            $context['error_class'] = $span->errorClass;
        }

        if ($span->status === 'error') {
            $this->logger->error('telemetry.span {span} failed', $context);

            return;
        }

        $this->logger->info('telemetry.span {span}', $context);
    }
}
