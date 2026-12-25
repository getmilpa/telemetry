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

use Milpa\Console\Events\ConsoleEvents;
use Milpa\Console\Events\OperationExecutedEvent;
use Milpa\Console\Events\OperationExecutingEvent;
use Milpa\Console\OperationRunner;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;

/**
 * Subscribes to `operation.executing` and `operation.executed` on {@see MilpaEventDispatcherInterface}
 * to emit child telemetry spans correlated with the active {@see ContextScope} (e.g. an inbound HTTP
 * request handled by {@see TelemetryMiddleware}).
 */
final class OperationTelemetrySubscriber
{
    use ExportsSpansSafely;

    /**
     * LIFO stack of in-flight operation spans supporting nested operation invocations safely.
     *
     * @var list<array{context: TelemetryContext, startWallNano: int, startHr: int}>
     */
    private array $stack = [];

    /**
     * @param (\Closure(): void)|null $onExportError Invoked without arguments once per export that throws.
     */
    public function __construct(
        private readonly ContextScope $scope,
        SpanExporterInterface $exporter,
        private readonly SensitiveDataRedactor $redactor = new SensitiveDataRedactor(),
        private readonly bool $enabled = true,
        ?\Closure $onExportError = null,
    ) {
        $this->exporter = $exporter;
        $this->onExportError = $onExportError;
    }

    /**
     * Registers `operation.executing` and `operation.executed` handlers on `$dispatcher`.
     */
    public function attach(MilpaEventDispatcherInterface $dispatcher): void
    {
        if (!$this->enabled) {
            return;
        }

        $dispatcher->subscribe(ConsoleEvents::EXECUTING, function (string $eventName, array $payload): void {
            $event = $payload['event'] ?? null;
            if (!$event instanceof OperationExecutingEvent) {
                return;
            }

            $parent = $this->scope->current();
            $childContext = $parent !== null ? $parent->childSpan() : TelemetryContext::fresh();

            $this->stack[] = [
                'context' => $childContext,
                'startWallNano' => (int) (microtime(true) * 1_000_000_000),
                'startHr' => hrtime(true),
            ];
        }, 100);

        $dispatcher->subscribe(ConsoleEvents::EXECUTED, function (string $eventName, array $payload): void {
            $event = $payload['event'] ?? null;
            if (!$event instanceof OperationExecutedEvent) {
                return;
            }

            $frame = array_pop($this->stack);
            $context = $frame['context'] ?? ($this->scope->current()?->childSpan() ?? TelemetryContext::fresh());
            $startWallNano = $frame['startWallNano'] ?? (int) (microtime(true) * 1_000_000_000);
            $durationMs = $frame !== null ? (hrtime(true) - $frame['startHr']) / 1_000_000.0 : 0.0;
            $endWallNano = $startWallNano + (int) ($durationMs * 1_000_000);

            $verdict = $event->error !== null
                ? 'error'
                : ($event->stopped ? 'stopped' : (OperationRunner::verdict($event->result) ? 'ok' : 'refused'));

            $attributes = $this->redactor->redact([
                'operation.name' => $event->operation->name,
                'operation.surface' => $event->surface,
                'operation.mutating' => $event->operation->mutating,
                'operation.verdict' => $verdict,
                'operation.short_circuited' => $event->shortCircuited,
                'operation.input' => $event->input,
            ]);

            $this->exportSafely(new SpanRecord(
                name: 'operation ' . $event->operation->name,
                kind: 'internal',
                traceId: $context->traceId,
                spanId: $context->spanId,
                parentSpanId: $context->parentSpanId,
                correlationId: $context->correlationId,
                startUnixNano: $startWallNano,
                endUnixNano: $endWallNano,
                durationMs: $durationMs,
                status: $event->error !== null ? 'error' : 'ok',
                attributes: $attributes,
                errorClass: $event->error !== null ? $event->error::class : null,
            ));
        }, -100);
    }
}
