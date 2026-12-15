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

namespace Milpa\Telemetry\Tests;

use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Console\OperationRunner;
use Milpa\Eventing\EventDispatcher;
use Milpa\Telemetry\ContextScope;
use Milpa\Telemetry\Exporters\InMemorySpanExporter;
use Milpa\Telemetry\Exporters\OtlpHttpSpanExporter;
use Milpa\Telemetry\Exporters\PsrLogSpanExporter;
use Milpa\Telemetry\OperationTelemetrySubscriber;
use Milpa\Telemetry\SensitiveDataRedactor;
use Milpa\Telemetry\TelemetryContext;
use Milpa\Telemetry\TelemetryMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

/**
 * F4.3 falsifiers for milpa/telemetry:
 * 1. Correlates HTTP -> OperationRunner child spans with zero credential/secret leakage.
 * 2. Guarantees zero cross-request leakage across sequential requests (including thrown exceptions).
 * 3. Guarantees zero exporter/logger/network calls when disabled.
 */
final class TelemetryFalsifierTest extends TestCase
{
    public function testHttpToOperationCorrelationRedactsAllSecretsAndPreservesTraceChain(): void
    {
        $scope = new ContextScope();
        $exporter = new InMemorySpanExporter();
        $dispatcher = new EventDispatcher(new NullLogger());

        $subscriber = new OperationTelemetrySubscriber($scope, $exporter);
        $subscriber->attach($dispatcher);

        $container = new class () implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('Not used');
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $runner = new OperationRunner($container, $dispatcher);
        $operation = new Operation(
            name: 'records:create',
            description: 'Create record.',
            handler: static fn (array $input): array => ['ok' => true, 'name' => $input['name']],
            mutating: true,
            effects: EffectProfile::unclassified(),
        );

        $middleware = new TelemetryMiddleware($scope, $exporter);

        $handler = new class ($runner, $operation) implements RequestHandlerInterface {
            public function __construct(
                private readonly OperationRunner $runner,
                private readonly Operation $operation,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $ctx = $request->getAttribute(TelemetryMiddleware::ATTRIBUTE);
                if (!$ctx instanceof TelemetryContext) {
                    throw new \RuntimeException('Missing telemetry context attribute.');
                }

                $this->runner->run($this->operation, [
                    'name' => 'Alpha',
                    'api_key' => 'sk-secret-key-999',
                    'nested' => [
                        'password' => 'top-secret-pass',
                        'header_copy' => 'Bearer leaked-jwt-token',
                    ],
                ], 'http');

                return new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}');
            }
        };

        $inboundTraceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $inboundParentSpan = '00f067aa0ba902b7';
        $request = (new ServerRequest('POST', '/records/create'))
            ->withHeader('traceparent', "00-{$inboundTraceId}-{$inboundParentSpan}-01")
            ->withHeader('X-Correlation-Id', 'corr-12345')
            ->withHeader('Authorization', 'Bearer inbound-secret-bearer')
            ->withHeader('Cookie', 'session=super-secret-cookie');

        $response = $middleware->process($request, $handler);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('corr-12345', $response->getHeaderLine('X-Correlation-Id'));
        self::assertStringStartsWith("00-{$inboundTraceId}-", $response->getHeaderLine('traceparent'));
        self::assertNull($scope->current());

        self::assertSame(2, $exporter->count());
        [$opSpan, $httpSpan] = $exporter->spans();

        // Correlation chain: inbound parent -> HTTP span -> Operation child span.
        self::assertSame($inboundTraceId, $httpSpan->traceId);
        self::assertSame($inboundParentSpan, $httpSpan->parentSpanId);
        self::assertSame('corr-12345', $httpSpan->correlationId);

        self::assertSame($inboundTraceId, $opSpan->traceId);
        self::assertSame($httpSpan->spanId, $opSpan->parentSpanId);
        self::assertSame('corr-12345', $opSpan->correlationId);
        self::assertSame('operation records:create', $opSpan->name);
        self::assertSame('ok', $opSpan->attributes['operation.verdict']);

        // Redaction invariant: ZERO secrets anywhere in spans or OTLP serialization.
        $serialized = json_encode([$opSpan->toOtlpArray(), $httpSpan->toOtlpArray()], \JSON_THROW_ON_ERROR);
        foreach (['sk-secret-key-999', 'top-secret-pass', 'leaked-jwt-token', 'inbound-secret-bearer', 'super-secret-cookie'] as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
        self::assertSame(SensitiveDataRedactor::MASK, $opSpan->attributes['operation.input']['api_key']);
        self::assertSame(SensitiveDataRedactor::MASK, $opSpan->attributes['operation.input']['nested']['password']);
        self::assertSame(SensitiveDataRedactor::MASK, $opSpan->attributes['operation.input']['nested']['header_copy']);
        self::assertSame('Alpha', $opSpan->attributes['operation.input']['name']);
    }

    public function testZeroCrossRequestLeakageEvenAfterExceptionInPersistentWorker(): void
    {
        $scope = new ContextScope();
        $exporter = new InMemorySpanExporter();
        $middleware = new TelemetryMiddleware($scope, $exporter);

        $failingHandler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('boom inside request 1');
            }
        };

        $okHandler = new class ($scope) implements RequestHandlerInterface {
            public ?TelemetryContext $seen = null;

            public function __construct(private readonly ContextScope $scope)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $this->scope->current();

                return new Response(200);
            }
        };

        $req1 = (new ServerRequest('GET', '/tenant-a'))
            ->withHeader('X-Correlation-Id', 'tenant-a-corr');

        try {
            $middleware->process($req1, $failingHandler);
            self::fail('Expected exception from request 1.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom inside request 1', $e->getMessage());
        }

        // Scope MUST be completely clean before request 2 begins.
        self::assertNull($scope->current());

        $req2 = new ServerRequest('GET', '/tenant-b');
        $res2 = $middleware->process($req2, $okHandler);

        self::assertNull($scope->current());
        self::assertNotNull($okHandler->seen);
        self::assertNotSame('tenant-a-corr', $okHandler->seen->correlationId);
        self::assertSame($okHandler->seen->correlationId, $res2->getHeaderLine('X-Correlation-Id'));

        [$span1, $span2] = $exporter->spans();
        self::assertSame('error', $span1->status);
        self::assertSame(\RuntimeException::class, $span1->errorClass);
        self::assertSame('tenant-a-corr', $span1->correlationId);
        self::assertSame('ok', $span2->status);
        self::assertNotSame($span1->traceId, $span2->traceId);
        self::assertNotSame($span1->correlationId, $span2->correlationId);
    }

    public function testDisabledTelemetryMakesZeroExporterLoggerOrHttpCalls(): void
    {
        $scope = new ContextScope();
        $exporter = new InMemorySpanExporter();
        $dispatcher = new EventDispatcher(new NullLogger());

        $subscriber = new OperationTelemetrySubscriber($scope, $exporter, enabled: false);
        $subscriber->attach($dispatcher);
        self::assertFalse($dispatcher->hasSubscribers('operation.executing'));

        $middleware = new TelemetryMiddleware($scope, $exporter, enabled: false);
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        $response = $middleware->process(new ServerRequest('GET', '/ping'), $handler);
        self::assertFalse($response->hasHeader('X-Correlation-Id'));
        self::assertSame(0, $exporter->count());

        $logCalls = 0;
        $logger = new class ($logCalls) extends AbstractLogger {
            public function __construct(private int &$calls)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ++$this->calls;
            }
        };
        $psrLogExporter = new PsrLogSpanExporter($logger, enabled: false);

        $httpCalls = 0;
        $httpClient = new class ($httpCalls) implements ClientInterface {
            public function __construct(private int &$calls)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                ++$this->calls;

                return new Response(200);
            }
        };
        $psr17 = new Psr17Factory();
        $otlpExporter = new OtlpHttpSpanExporter(
            endpoint: 'https://collector.example.test/v1/traces',
            serviceName: 'demo',
            httpClient: $httpClient,
            requestFactory: $psr17,
            streamFactory: $psr17,
            enabled: false,
        );

        $ctx = TelemetryContext::fresh();
        $dummySpan = new \Milpa\Telemetry\SpanRecord(
            name: 'noop',
            kind: 'internal',
            traceId: $ctx->traceId,
            spanId: $ctx->spanId,
            parentSpanId: null,
            correlationId: $ctx->correlationId,
            startUnixNano: 1,
            endUnixNano: 2,
            durationMs: 0.001,
            status: 'ok',
        );

        $psrLogExporter->export($dummySpan);
        $otlpExporter->export($dummySpan);

        self::assertSame(0, $logCalls);
        self::assertSame(0, $httpCalls);
    }
}
