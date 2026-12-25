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

use Throwable;

/**
 * Isolates a single export attempt and its optional loss notification from application work.
 *
 * @internal
 */
trait ExportsSpansSafely
{
    private readonly ?SpanExporterInterface $exporter;

    /** @var (\Closure(): void)|null */
    private readonly ?\Closure $onExportError;

    private function exportSafely(SpanRecord $span): void
    {
        try {
            $this->exporter?->export($span);
        } catch (Throwable) {
            // A sink may already have written the span. Never retry or expose its exception.
            try {
                ($this->onExportError)?->__invoke();
            } catch (Throwable) {
                // Failure reporting must also leave the application outcome intact.
            }
        }
    }
}
