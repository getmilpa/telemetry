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
    use ExportsSpansSafely;

    public const string ATTRIBUTE = 'milpa.telemetry.context';

    /**
     * @param (\Closure(): void)|null $onExportError Invoked without arguments once per export that throws.
     */
    public function __construct(
        private ContextScope $scope,
        ?SpanExporterInterface $exporter = null,
        private SensitiveDataRedactor $redactor = new SensitiveDataRedactor(),
        private bool $enabled = true,
        ?\Closure $onExportError = null,
    ) {
        $this->exporter = $exporter;
        $this->onExportError = $onExportError;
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
            $response = null;
            $errorClass = null;

            try {
                $response = $handler->handle($request);
            } catch (Throwable $error) {
                $errorClass = $error::class;
                throw $error;
            } finally {
                if ($this->exporter !== null) {
                    $durationMs = (hrtime(true) - $startHr) / 1_000_000.0;
                    $status = $response?->getStatusCode();
                    $attributes = ['http.method' => $method, 'http.path' => $path];
                    if ($status !== null) {
                        $attributes['http.status_code'] = $status;
                    }

                    $this->exportSafely(new SpanRecord(
                        name: 'HTTP ' . $method . ' ' . $path,
                        kind: 'server',
                        traceId: $context->traceId,
                        spanId: $context->spanId,
                        parentSpanId: $context->parentSpanId,
                        correlationId: $context->correlationId,
                        startUnixNano: $startWallNano,
                        endUnixNano: $startWallNano + (int) ($durationMs * 1_000_000),
                        durationMs: $durationMs,
                        status: $status === null || $status >= 500 ? 'error' : 'ok',
                        attributes: $this->redactor->redact($attributes),
                        errorClass: $errorClass,
                    ));
                }
            }

            return $response
                ->withHeader('X-Correlation-Id', $context->correlationId)
                ->withHeader('traceparent', $context->toTraceparent());
        });
    }
}
