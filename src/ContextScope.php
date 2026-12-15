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
 * Request-scoped active {@see TelemetryContext} holder with guaranteed restoration in `finally`
 * so long-running worker processes never leak correlation identity across sequential requests.
 */
final class ContextScope
{
    private ?TelemetryContext $current = null;

    /**
     * Returns the currently active {@see TelemetryContext}, or `null` outside an active scope.
     */
    public function current(): ?TelemetryContext
    {
        return $this->current;
    }

    /**
     * Executes `$callback` with `$context` active and unconditionally restores the previous context.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(TelemetryContext $context, callable $callback): mixed
    {
        $previous = $this->current;
        $this->current = $context;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}
