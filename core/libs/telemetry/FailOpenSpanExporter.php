<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Phalcon\Logger\LoggerInterface;

/**
 * Wraps the OTLP exporter so a failed export (collector down, slow or refusing) is one warning in Gaia's log and the
 * batch is dropped: it never throws into the request or the worker, and is never retried.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class FailOpenSpanExporter implements SpanExporterInterface
{
    /**
     * The log line of a failed export.
     */
    const FAILED = 'trace export failed';

    /**
     * @var SpanExporterInterface
     */
    private $exporter;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param SpanExporterInterface $exporter
     * @param LoggerInterface $logger
     */
    public function __construct(SpanExporterInterface $exporter, LoggerInterface $logger)
    {
        $this->exporter = $exporter;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $spans = is_array($batch) ? $batch : iterator_to_array($batch, false);
        try {
            $exported = (bool) $this->exporter->export($spans, $cancellation)->await();
            $reason = null;
        } catch (\Throwable $error) {
            $exported = false;
            $reason = $error->getMessage();
        }
        if (!$exported) {
            $this->warn(['spans' => count($spans)] + ($reason === null ? [] : ['error' => $reason]));
        }

        return new CompletedFuture($exported);
    }

    /**
     * {@inheritdoc}
     */
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        try {
            return $this->exporter->shutdown($cancellation);
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        try {
            return $this->exporter->forceFlush($cancellation);
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * @param array $context
     * @return void
     */
    private function warn(array $context): void
    {
        try {
            $this->logger->warning(self::FAILED, $context);
        } catch (\Throwable $ignored) {
            // A broken log must not fail the request either.
        }
    }
}
