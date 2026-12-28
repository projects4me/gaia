<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Phalcon\Logger\LoggerInterface;

/**
 * Writes the integration telemetry lines (Process Platform — Observability §4.1, §8; PP-007), from which the Loki
 * rules in observability/rules/gaia-integrations.yaml build the Integrations dashboard.
 *
 * - `integration.call`: one line per external call attempt: connector, operation, connection_id, http_status,
 *   outcome (`ok` or the failure's error class, `timeout` for a call that ran out of time), duration_ms, retry_after
 *   when the remote asked for one, and the job's trace_id.
 * - `integration.webhook`: one line per inbound webhook that reached a connection (refusals before a connection is known, such as an unknown
 *   connection or hook secret, are not counted): connector, connection_id,
 *   event_type and result (verified, duplicate, rejected or dropped).
 *
 * The lines carry no request or response bodies, no headers and no credentials: only the fields above, and the
 * logger's own redaction still applies. A failed log write never fails the call or the delivery.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationLog
{
    public const CALL = 'integration.call';
    public const WEBHOOK = 'integration.webhook';

    public const OUTCOME_OK = 'ok';

    public const VERIFIED = 'verified';
    public const REJECTED = 'rejected';
    public const DUPLICATE = 'duplicate';
    public const DROPPED = 'dropped';
    public const HANDSHAKE = 'handshake';

    private ?LoggerInterface $logger;

    /**
     * @param LoggerInterface|null $logger The application logger; the global one when null
     */
    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * @param string $connector The connector key
     * @param string $operation
     * @param string $connectionId
     * @param string $outcome OUTCOME_OK or the failure's error class
     * @param int $durationMs
     * @param int|null $httpStatus
     * @param string|null $retryAfter The Retry-After the remote sent, when it was honoured
     * @param string|null $traceId The job's trace id
     * @return void
     */
    public function call(
        string $connector,
        string $operation,
        string $connectionId,
        string $outcome,
        int $durationMs,
        ?int $httpStatus = null,
        ?string $retryAfter = null,
        ?string $traceId = null
    ): void {
        $this->write(self::CALL, array_filter([
            'event' => self::CALL,
            'connector' => $connector,
            'operation' => $operation,
            'connection_id' => $connectionId,
            'http_status' => $httpStatus,
            'outcome' => $outcome,
            'duration_ms' => $durationMs,
            'retry_after' => $retryAfter,
            'trace_id' => $traceId,
        ], static function ($value) {
            return $value !== null;
        }));
    }

    /**
     * @param string $connector The connector key
     * @param string $connectionId
     * @param string|null $eventType Null when the delivery was refused before its event was read
     * @param string $result VERIFIED, DUPLICATE, REJECTED, DROPPED or HANDSHAKE (answered, D-018)
     * @return void
     */
    public function webhook(string $connector, string $connectionId, ?string $eventType, string $result): void
    {
        $this->write(self::WEBHOOK, array_filter([
            'event' => self::WEBHOOK,
            'connector' => $connector,
            'connection_id' => $connectionId,
            'event_type' => $eventType,
            'result' => $result,
        ], static function ($value) {
            return $value !== null;
        }));
    }

    /**
     * @param string $message
     * @param array $context
     * @return void
     */
    private function write(string $message, array $context): void
    {
        global $logger;

        $target = $this->logger ?? $logger;
        if ($target === null) {
            return;
        }
        try {
            $target->info($message, $context);
        } catch (\Throwable $e) {
            // Telemetry never fails the work it reports on.
        }
    }
}
