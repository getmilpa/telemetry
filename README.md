<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Telemetry

> Opt-in **PSR-15 correlation middleware**, **`OperationRunner` child spans**, **PSR-3 structured logging**, automatic **credential redaction**, and optional **OTLP over HTTP export** — zero calls when off, zero cross-request leakage, PHPStan Level 8 clean.

[![CI](https://github.com/getmilpa/telemetry/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/telemetry/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/telemetry.svg)](https://packagist.org/packages/milpa/telemetry)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/telemetry/)

## Install

```bash
composer require milpa/telemetry
```

Or via Milpa's governed capability path:

```bash
php bin/coa capabilities:enable telemetry
```

## Quick example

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

## Guarantees

- **HTTP → Operation correlation:** `TelemetryMiddleware` parses or generates W3C `traceparent` + `X-Correlation-Id`; `OperationTelemetrySubscriber` attaches every executed operation as a child span with matching `traceId`, `parentSpanId`, and `correlationId`.
- **Zero cross-request leakage:** `ContextScope` restores previous state unconditionally inside `finally`, even when handlers throw.
- **Credential redaction:** `SensitiveDataRedactor` masks authorization headers, cookies, tokens, passwords, API keys, and secrets before spans reach any exporter.
- **Zero calls when off:** setting `enabled: false` on `OtlpHttpSpanExporter`, `TelemetryMiddleware`, or `OperationTelemetrySubscriber` produces zero HTTP or log calls.

## Export failures

Both the middleware and the operation subscriber attempt each span once. If the exporter throws, the caller still receives the response with both correlation headers or the original application exception. A sink may have written the span before throwing, so the library never retries it. HTTP 404 keeps `status=ok`. HTTP 5xx and handler exceptions produce `status=error`.

Use the optional `onExportError` callback to count failed attempts. It receives no arguments, and its own failures are isolated. Keep it fast and independent of the exporter.

```php
$failedExports = 0;
$countFailure = static function () use (&$failedExports): void {
    ++$failedExports;
};

$middleware = new TelemetryMiddleware($scope, $exporter, onExportError: $countFailure);
(new OperationTelemetrySubscriber($scope, $exporter, onExportError: $countFailure))->attach($dispatcher);
```

## Documentation

**Full API reference: [getmilpa.github.io/telemetry](https://getmilpa.github.io/telemetry/)** —
generated straight from the source DocBlocks and dressed with the Milpa design system.

Bundled agent skill: [`skills/telemetry/SKILL.md`](skills/telemetry/SKILL.md).

## License

[Apache-2.0](LICENSE) © Rodrigo Vicente - TeamX Agency.

---

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=telemetry)**.
