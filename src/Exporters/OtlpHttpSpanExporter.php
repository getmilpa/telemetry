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

namespace Milpa\Telemetry\Exporters;

use Milpa\Telemetry\SpanExporterInterface;
use Milpa\Telemetry\SpanRecord;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Optional OTLP/HTTP JSON span exporter over standard PSR-18 / PSR-17 interfaces.
 *
 * Performs **zero** network or factory calls when `$enabled` is `false`.
 */
final readonly class OtlpHttpSpanExporter implements SpanExporterInterface
{
    /**
     * @param array<string, string> $headers optional static headers (e.g. collector routing headers)
     */
    public function __construct(
        private string $endpoint,
        private string $serviceName,
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private bool $enabled = true,
        private array $headers = [],
    ) {
    }

    /**
     * Sends `$span` as an OTLP/JSON `resourceSpans` payload when enabled; no-op when disabled.
     */
    public function export(SpanRecord $span): void
    {
        if (!$this->enabled) {
            return;
        }

        $payload = [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => [
                            ['key' => 'service.name', 'value' => ['stringValue' => $this->serviceName]],
                        ],
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => [
                                'name' => 'milpa/telemetry',
                            ],
                            'spans' => [
                                $span->toOtlpArray(),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $request = $this->requestFactory
            ->createRequest('POST', $this->endpoint)
            ->withHeader('Content-Type', 'application/json');

        foreach ($this->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $stream = $this->streamFactory->createStream(json_encode($payload, \JSON_THROW_ON_ERROR));
        $this->httpClient->sendRequest($request->withBody($stream));
    }
}
