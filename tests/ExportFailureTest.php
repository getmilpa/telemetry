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
use Milpa\Telemetry\OperationTelemetrySubscriber;
use Milpa\Telemetry\SpanExporterInterface;
use Milpa\Telemetry\SpanRecord;
use Milpa\Telemetry\TelemetryContext;
use Milpa\Telemetry\TelemetryMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

final class ExportFailureTest extends TestCase
{
    /** @var list<SpanRecord> */
    private array $attempts = [];

    /** @var list<int> Argument count for each loss notification. */
    private array $notifications = [];

    private SpanExporterInterface $exporter;

    protected function setUp(): void
    {
        $this->exporter = $this->createStub(SpanExporterInterface::class);
        $this->exporter->method('export')->willReturnCallback(function (SpanRecord $span): never {
            $this->attempts[] = $span;
            throw new \Error('Exporter failed after the write.');
        });
    }

    private function countDrop(): void
    {
        $this->notifications[] = \func_num_args();
    }

    #[TestWith([200, 'ok'])]
    #[TestWith([404, 'ok'])]
    #[TestWith([500, 'error'])]
    public function testExporterFailurePreservesTheResponseAndAttemptsOneSpan(int $code, string $status): void
    {
        $scope = new ContextScope();
        $middleware = new TelemetryMiddleware($scope, $this->exporter);
        $original = new Response($code, ['X-Result' => 'done'], 'payload');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willReturn($original);
        $request = new ServerRequest('GET', '/results', ['X-Correlation-Id' => 'request-1']);

        $response = $middleware->process($request, $handler);

        self::assertNull($scope->current());
        self::assertCount(1, $this->attempts);
        $span = $this->attempts[0];
        self::assertSame($code, $span->attributes['http.status_code']);
        self::assertSame($status, $span->status);
        self::assertNull($span->errorClass);
        self::assertSame($code, $response->getStatusCode());
        self::assertSame($original->getBody(), $response->getBody());
        self::assertSame('done', $response->getHeaderLine('X-Result'));
        self::assertSame('request-1', $response->getHeaderLine('X-Correlation-Id'));
        self::assertSame("00-{$span->traceId}-{$span->spanId}-01", $response->getHeaderLine('traceparent'));
    }

    public function testHandlerExceptionSurvivesExporterAndObserverFailures(): void
    {
        $scope = new ContextScope();
        $middleware = new TelemetryMiddleware($scope, $this->exporter, onExportError: function (): never {
            $this->countDrop();
            throw new \RuntimeException('Counter unavailable.');
        });
        $original = new \DomainException('Handler failed.');
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException($original);

        try {
            $middleware->process(new ServerRequest('POST', '/orders'), $handler);
            self::fail('The handler exception must reach the caller.');
        } catch (\DomainException $error) {
            self::assertSame($original, $error);
        }

        self::assertNull($scope->current());
        self::assertSame([0], $this->notifications);
        self::assertCount(1, $this->attempts);
        self::assertSame('error', $this->attempts[0]->status);
        self::assertSame($original::class, $this->attempts[0]->errorClass);
        self::assertArrayNotHasKey('http.status_code', $this->attempts[0]->attributes);
    }

    public function testOnlyFailedAttemptsCountAndTheOuterScopeIsRestored(): void
    {
        $scope = new ContextScope();
        $outer = TelemetryContext::fresh();
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response());
        $request = new ServerRequest('GET', '/ping');
        $working = new InMemorySpanExporter();

        $scope->run($outer, function () use ($scope, $outer, $handler, $request, $working): void {
            foreach ([null, $working, $this->exporter] as $exporter) {
                $middleware = new TelemetryMiddleware($scope, $exporter, onExportError: $this->countDrop(...));
                $response = $middleware->process($request, $handler);
                self::assertTrue($response->hasHeader('traceparent'));
                self::assertSame($outer, $scope->current());
                self::assertSame($exporter === $this->exporter ? [0] : [], $this->notifications);
            }
        });

        self::assertNull($scope->current());
        self::assertCount(1, $this->attempts);
        self::assertSame(1, $working->count());
    }

    public function testOperationExportFailuresStayInsideTheSubscriber(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $dispatcher = new EventDispatcher($logger);
        $subscriber = new OperationTelemetrySubscriber(new ContextScope(), $this->exporter, onExportError: $this->countDrop(...));
        $subscriber->attach($dispatcher);
        $seen = 0;
        $dispatcher->subscribe(ConsoleEvents::EXECUTED, static function () use (&$seen): void {
            ++$seen;
        }, -200);

        $runner = new OperationRunner($this->createStub(ContainerInterface::class), $dispatcher);
        $ok = new Operation('demo:ok', 'Succeeds.', static fn (): array => ['ok' => true]);
        self::assertSame(['ok' => true], $runner->run($ok, [], 'cli'));
        $original = new \LogicException('Operation failed.');
        $fail = new Operation('demo:fail', 'Fails.', static fn (): never => throw $original);
        try {
            $runner->run($fail, [], 'cli');
            self::fail('The operation exception must reach the caller.');
        } catch (\LogicException $error) {
            self::assertSame($original, $error);
        }

        self::assertSame(2, $seen);
        self::assertSame([0, 0], $this->notifications);
        self::assertCount(2, $this->attempts);
        self::assertSame('ok', $this->attempts[0]->status);
        self::assertSame('error', $this->attempts[1]->status);
        self::assertSame($original::class, $this->attempts[1]->errorClass);
    }
}
