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

/**
 * In-memory {@see SpanExporterInterface} for tests and local inspection.
 */
final class InMemorySpanExporter implements SpanExporterInterface
{
    /** @var list<SpanRecord> */
    private array $spans = [];

    /**
     * Stores `$span` in memory.
     */
    public function export(SpanRecord $span): void
    {
        $this->spans[] = $span;
    }

    /**
     * Returns all exported spans in export order.
     *
     * @return list<SpanRecord>
     */
    public function spans(): array
    {
        return $this->spans;
    }

    /**
     * Number of exported spans collected so far.
     */
    public function count(): int
    {
        return \count($this->spans);
    }

    /**
     * Clears all stored spans.
     */
    public function reset(): void
    {
        $this->spans = [];
    }
}
