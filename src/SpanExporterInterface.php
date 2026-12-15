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
 * Single-method sink port for finished {@see SpanRecord} telemetry spans.
 */
interface SpanExporterInterface
{
    /**
     * Exports a completed span.
     */
    public function export(SpanRecord $span): void;
}
