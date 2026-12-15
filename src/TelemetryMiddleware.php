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

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * PSR-15 correlation and HTTP tracing middleware.
 *
 * Propagates or creates a W3C {@see TelemetryContext}, scopes it strictly to the request lifetime
 * via {@see ContextScope::run()} (zero cross-request leakage), attaches correlation headers to the
 * response, and exports a redacted server span when enabled.
 */
final readonly class TelemetryMiddleware implements MiddlewareInterface
{
    public const string ATTRIBUTE = 'milpa.telemetry.context';

    public function __construct(
        private ContextScope $scope,
        private ?SpanExporterInterface $exporter = null,
        private SensitiveDataRedactor $redactor = new SensitiveDataRedactor(),
        private bool $enabled = true,
    ) {
    }

    /**
     * Wraps `$handler->handle($request)` inside an isolated correlation scope and exports an HTTP span.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->enabled) {
            return $handler->handle($request);
        }

        $headerLines = [];
        foreach (array_keys($request->getHeaders()) as $name) {
            $headerLines[$name] = $request->getHeaderLine($name);
        }

        $context = TelemetryContext::fromHeaders($headerLines);
        $request = $request->withAttribute(self::ATTRIBUTE, $context);

        $startWallNano = (int) (microtime(true) * 1_000_000_000);
        $startHr = hrtime(true);

        return $this->scope->run($context, function () use ($request, $handler, $context, $startWallNano, $startHr): ResponseInterface {
            $method = strtoupper($request->getMethod());
            $path = $request->getUri()->getPath();

            try {
                $response = $handler->handle($request);
                $durationMs = (hrtime(true) - $startHr) / 1_000_000.0;
                $endWallNano = $startWallNano + (int) ($durationMs * 1_000_000);
                $status = $response->getStatusCode();

                $this->exporter?->export(new SpanRecord(
                    name: 'HTTP ' . $method . ' ' . $path,
                    kind: 'server',
                    traceId: $context->traceId,
                    spanId: $context->spanId,
                    parentSpanId: $context->parentSpanId,
                    correlationId: $context->correlationId,
                    startUnixNano: $startWallNano,
                    endUnixNano: $endWallNano,
                    durationMs: $durationMs,
                    status: $status >= 500 ? 'error' : 'ok',
                    attributes: $this->redactor->redact([
                        'http.method' => $method,
                        'http.path' => $path,
                        'http.status_code' => $status,
                    ]),
                ));

                return $response
                    ->withHeader('X-Correlation-Id', $context->correlationId)
                    ->withHeader('traceparent', $context->toTraceparent());
            } catch (Throwable $e) {
                $durationMs = (hrtime(true) - $startHr) / 1_000_000.0;
                $endWallNano = $startWallNano + (int) ($durationMs * 1_000_000);

                $this->exporter?->export(new SpanRecord(
                    name: 'HTTP ' . $method . ' ' . $path,
                    kind: 'server',
                    traceId: $context->traceId,
                    spanId: $context->spanId,
                    parentSpanId: $context->parentSpanId,
                    correlationId: $context->correlationId,
                    startUnixNano: $startWallNano,
                    endUnixNano: $endWallNano,
                    durationMs: $durationMs,
                    status: 'error',
                    attributes: $this->redactor->redact([
                        'http.method' => $method,
                        'http.path' => $path,
                    ]),
                    errorClass: $e::class,
                ));

                throw $e;
            }
        });
    }
}
