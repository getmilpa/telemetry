---
name: milpa-telemetry
description: Use milpa/telemetry for opt-in PSR-15 HTTP-to-Operation correlation, PSR-3 structured spans, credential redaction, and optional OTLP over HTTP export.
---

# Using `milpa/telemetry`

Correlate HTTP requests with `OperationRunner` child spans using W3C `traceparent` and `X-Correlation-Id` while redacting credentials and preventing cross-request state leaks.

## 1. Wire correlation middleware and operation subscriber

```php
use Milpa\Telemetry\ContextScope;
use Milpa\Telemetry\Exporters\PsrLogSpanExporter;
use Milpa\Telemetry\OperationTelemetrySubscriber;
use Milpa\Telemetry\TelemetryMiddleware;

$scope = new ContextScope();
$exporter = new PsrLogSpanExporter($logger);

$middleware = new TelemetryMiddleware($scope, $exporter);
(new OperationTelemetrySubscriber($scope, $exporter))->attach($dispatcher);
```

## 2. Optional OTLP over HTTP export (zero calls when disabled)

```php
use Milpa\Telemetry\Exporters\OtlpHttpSpanExporter;

$otlp = new OtlpHttpSpanExporter(
    endpoint: $otlpEndpoint,
    serviceName: '<service>',
    httpClient: $psr18Client,
    requestFactory: $psr17Factory,
    streamFactory: $psr17Factory,
    enabled: $telemetryEnabled,
);
```
