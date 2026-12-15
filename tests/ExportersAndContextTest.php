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

use Milpa\Command\Operation;
use Milpa\Console\Events\ConsoleEvents;
use Milpa\Console\OperationRunner;
use Milpa\Eventing\EventDispatcher;
use Milpa\Telemetry\ContextScope;
use Milpa\Telemetry\Exporters\InMemorySpanExporter;
use Milpa\Telemetry\Exporters\OtlpHttpSpanExporter;
use Milpa\Telemetry\Exporters\PsrLogSpanExporter;
use Milpa\Telemetry\OperationTelemetrySubscriber;
use Milpa\Telemetry\SensitiveDataRedactor;
use Milpa\Telemetry\SpanRecord;
use Milpa\Telemetry\TelemetryContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class ExportersAndContextTest extends TestCase
{
    public function testContextSanitizesMalformedTraceparentAndCorrelationHeaders(): void
    {
        $fromRequestId = TelemetryContext::fromHeaders([
            'X-Request-Id' => 'req-99',
            'traceparent' => '00-00000000000000000000000000000000-0000000000000000-01',
        ]);
        self::assertSame('req-99', $fromRequestId->correlationId);
        self::assertNull($fromRequestId->parentSpanId);
        self::assertSame(32, \strlen($fromRequestId->traceId));

        // CRLF injection attempt in correlation header is rejected safely.
        $injected = TelemetryContext::fresh("bad\r\nX-Injected: yes");
        self::assertSame($injected->traceId, $injected->correlationId);

        $valid = TelemetryContext::fresh('safe_id-1.2');
        self::assertSame('safe_id-1.2', $valid->correlationId);
    }

    public function testPsrLogAndOtlpExportersEmitStructuredPayloads(): void
    {
        /** @var list<array{level: mixed, message: string, context: array<mixed, mixed>}> $records */
        $records = [];
        $logger = new class ($records) extends AbstractLogger {
            /** @param list<array{level: mixed, message: string, context: array<mixed, mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $logExporter = new PsrLogSpanExporter($logger);

        $ctx = TelemetryContext::fresh('corr-export');
        $okSpan = new SpanRecord(
            name: 'HTTP GET /ping',
            kind: 'server',
            traceId: $ctx->traceId,
            spanId: $ctx->spanId,
            parentSpanId: null,
            correlationId: $ctx->correlationId,
            startUnixNano: 1000,
            endUnixNano: 2500,
            durationMs: 1.5,
            status: 'ok',
            attributes: [
                'flag' => true,
                'count' => 3,
                'ratio' => 0.75,
                'label' => 'ok',
                'meta' => ['a' => 1],
            ],
        );
        $errSpan = new SpanRecord(
            name: 'operation demo:fail',
            kind: 'internal',
            traceId: $ctx->traceId,
            spanId: $ctx->childSpan()->spanId,
            parentSpanId: $ctx->spanId,
            correlationId: $ctx->correlationId,
            startUnixNano: 3000,
            endUnixNano: 4000,
            durationMs: 1.0,
            status: 'error',
            attributes: [],
            errorClass: \RuntimeException::class,
        );

        $logExporter->export($okSpan);
        $logExporter->export($errSpan);

        self::assertCount(2, $records);
        self::assertSame('info', $records[0]['level']);
        self::assertSame('error', $records[1]['level']);
        self::assertSame(\RuntimeException::class, $records[1]['context']['error_class']);

        /** @var list<RequestInterface> $sent */
        $sent = [];
        $client = new class ($sent) implements ClientInterface {
            /** @param list<RequestInterface> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $request;

                return new Response(200);
            }
        };
        $psr17 = new Psr17Factory();
        $otlp = new OtlpHttpSpanExporter(
            endpoint: 'https://collector.example.test/v1/traces',
            serviceName: 'milpa-test',
            httpClient: $client,
            requestFactory: $psr17,
            streamFactory: $psr17,
            enabled: true,
            headers: ['X-Collector-Tenant' => 'lab'],
        );

        $otlp->export($okSpan);
        $otlp->export($errSpan);

        self::assertCount(2, $sent);
        self::assertSame('lab', $sent[0]->getHeaderLine('X-Collector-Tenant'));
        $body = json_decode((string) $sent[0]->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('milpa-test', $body['resourceSpans'][0]['resource']['attributes'][0]['value']['stringValue']);
        self::assertSame(2, $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['kind']);

        $errBody = json_decode((string) $sent[1]->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(2, $errBody['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['status']['code']);
        self::assertSame(\RuntimeException::class, $errBody['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['status']['message']);
    }

    public function testOperationSubscriberHandlesRefusalErrorIgnoresNonEventsAndInMemoryReset(): void
    {
        $scope = new ContextScope();
        $exporter = new InMemorySpanExporter();
        $dispatcher = new EventDispatcher(new NullLogger());
        $redactor = new SensitiveDataRedactor(['custom_pin']);

        (new OperationTelemetrySubscriber($scope, $exporter, $redactor))->attach($dispatcher);

        // Non-matching payload types are safely ignored.
        $dispatcher->dispatch(ConsoleEvents::EXECUTING, ['event' => 'not-an-event']);
        $dispatcher->dispatch(ConsoleEvents::EXECUTED, ['event' => 'not-an-event']);
        self::assertSame(0, $exporter->count());

        $container = new class () implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('Unused');
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $runner = new OperationRunner($container, $dispatcher);

        $refusingOp = new Operation(
            name: 'demo:refuse',
            description: 'Refuses input.',
            handler: static fn (): array => ['ok' => false, 'code' => 'denied'],
        );
        $runner->run($refusingOp, ['custom_pin' => '9999', 'bearer_copy' => 'Bearer abc'], 'cli');

        $throwingOp = new Operation(
            name: 'demo:throw',
            description: 'Throws exception.',
            handler: static function (): never {
                throw new \LogicException('bad state');
            },
        );
        try {
            $runner->run($throwingOp, [], 'cli');
        } catch (\LogicException) {
        }

        self::assertSame(2, $exporter->count());
        [$refusedSpan, $errorSpan] = $exporter->spans();
        self::assertSame('refused', $refusedSpan->attributes['operation.verdict']);
        self::assertSame(SensitiveDataRedactor::MASK, $refusedSpan->attributes['operation.input']['custom_pin']);
        self::assertSame(SensitiveDataRedactor::MASK, $refusedSpan->attributes['operation.input']['bearer_copy']);
        self::assertSame('error', $errorSpan->status);
        self::assertSame(\LogicException::class, $errorSpan->errorClass);

        $exporter->reset();
        self::assertSame(0, $exporter->count());
    }
}
