<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Logger\LoggerInterface;

/**
 * A connection's circuit breaker (Integrations D-009), applied after each call on the caller's connection, so its
 * writes join the transaction of the call's success or of its after-failure writes:
 *
 * - every failed call but a rate-limited one adds one to failureStreak; any call that returns resets it;
 * - closed → open once failureStreak reaches circuit.pauseAfterFailures (the connector layer; 5 by default);
 * - open → half-open when circuitRetryAt passes, 1 min × 2^(openings - 1) after the opening, at most a day: with the
 *   default threshold that is the doc's 1 min × 2^(n - 5) for n consecutive failures;
 * - half-open → closed when a call returns, or open again, with the next backoff, when the probe fails.
 *
 * - at circuit.disableAfterFailures (the connector layer; 40 by default, 100 at most) the connection is disabled, with
 *   disabledReason circuit and disabledAt, and its owner and the workspace's manager are notified once
 *   (ConnectionDisabledNotice); it keeps its key held (status disabled, ConnectionKeyHolds) and an admin can set it active
 *   only after a successful test (integrationconnectionBehavior), which also closes the circuit and resets the streak.
 *
 * Opening holds the key connection:<id> until circuitRetryAt (ConnectionKeyHolds) and sets its cap to 1
 * (RuntimeKeyCaps), so the jobs stay queued and the half-open circuit runs one probe; closing releases the key and
 * restores the effective cap. Half-open is not stored: it is an open circuit whose circuitRetryAt has passed, since the
 * only attempt that could store it is the probe, whose outcome replaces it in the same transaction.
 *
 * The key writes are best-effort, in a savepoint: one that fails is logged and rolled back alone, so it never undoes
 * the circuit's row, the delivery or a call that already returned; the worker's start-up sync repairs the key.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CircuitBreaker
{
    public const CLOSED = 'closed';
    public const OPEN = 'open';

    /**
     * Integrationconnection.disabledReason of a connection this breaker disabled.
     */
    public const DISABLED_BY_CIRCUIT = 'circuit';

    /**
     * The backoff of the first opening, in seconds.
     */
    public const BASE_BACKOFF_SECONDS = 60;

    /**
     * The longest backoff, in seconds.
     */
    public const MAX_BACKOFF_SECONDS = 86400;

    private const NOW = '(now() AT TIME ZONE \'UTC\')';

    private const SAVEPOINT = 'circuit_keys';

    private AdapterInterface $db;
    private ConnectionKeyHolds $holds;
    private RuntimeKeyCaps $caps;
    private LimitResolver $resolver;
    private ?LoggerInterface $logger;
    private ConnectionDisabledNotice $notice;
    private ProtectionLog $protectionLog;

    /**
     * @param AdapterInterface        $db       The caller's connection
     * @param ConnectionKeyHolds|null $holds    Defaults to holds on $db
     * @param RuntimeKeyCaps|null     $caps     Defaults to caps on $db
     * @param LimitResolver|null      $resolver Defaults to the configured catalog and system values
     * @param LoggerInterface|null    $logger   Logs a key write that failed; the global logger when null
     * @param ConnectionDisabledNotice|null $notice Defaults to the notice on $db
     * @param ProtectionLog|null      $protectionLog Writes the circuit.transition line of each state change
     */
    public function __construct(
        AdapterInterface $db,
        ?ConnectionKeyHolds $holds = null,
        ?RuntimeKeyCaps $caps = null,
        ?LimitResolver $resolver = null,
        ?LoggerInterface $logger = null,
        ?ConnectionDisabledNotice $notice = null,
        ?ProtectionLog $protectionLog = null
    ) {
        $this->protectionLog = $protectionLog ?? new ProtectionLog();
        $this->db = $db;
        $this->notice = $notice ?? new ConnectionDisabledNotice($db);
        $this->logger = $logger;
        $this->resolver = $resolver ?? LimitResolver::fromConfig();
        if ($holds === null || $caps === null) {
            $queue = new PostgresJobQueue($db, RuntimeConfig::fromSettings());
            $holds = $holds ?? new ConnectionKeyHolds($db, $queue);
            $caps = $caps ?? new RuntimeKeyCaps($queue, $this->resolver);
        }
        $this->holds = $holds;
        $this->caps = $caps;
    }

    /**
     * A call failed: count it, and open the circuit when the streak reaches the threshold or a half-open probe failed.
     * A failure while the circuit is open and not yet due (a call that started before it opened) only counts.
     *
     * @param string          $connectionId
     * @param ConnectorLimits $limits The connector's limits, the layer the circuit.* thresholds are read from
     * @param string|null     $lastError The failure's message, masked, for the notice of a disabled connection
     * @return void
     */
    public function failed(string $connectionId, ConnectorLimits $limits, ?string $lastError = null): void
    {
        $row = $this->db->fetchOne(
            'UPDATE integration_connections SET "failureStreak" = COALESCE("failureStreak", 0) + 1'
            . ' WHERE id = ? AND deleted = false'
            . ' RETURNING "failureStreak", "circuitState", "connectorKey", "circuitOpenings", status,'
            . ' ("circuitRetryAt" IS NULL OR "circuitRetryAt" <= ' . self::NOW . ') AS due',
            Enum::FETCH_ASSOC,
            [$connectionId]
        );
        if (!$row) {
            return;
        }
        $scope = LimitScope::system()->withConnectorLimits($limits);
        if ($row['status'] !== ConnectionStatus::DISABLED
            && (int) $row['failureStreak'] >= (int) $this->resolver->effective('circuit.disableAfterFailures', $scope)
        ) {
            $this->disable($connectionId, (int) $row['failureStreak'], $lastError, (string) $row['connectorKey'], (string) $row['circuitState']);
            return;
        }
        if ($row['circuitState'] === self::OPEN) {
            if (in_array($row['due'], [true, 't', '1', 1], true)) {
                $this->open($connectionId, (int) $row['circuitOpenings'] + 1, (string) $row['connectorKey'], self::OPEN);
            }
            return;
        }
        $threshold = (int) $this->resolver->effective('circuit.pauseAfterFailures', $scope);
        if ((int) $row['failureStreak'] >= $threshold) {
            $this->open($connectionId, 1, (string) $row['connectorKey'], self::CLOSED);
        }
    }

    /**
     * A call returned: reset the streak, and close the circuit if it was open.
     *
     * @param string $connectionId
     * @return void
     */
    public function succeeded(string $connectionId): void
    {
        $closed = $this->db->fetchAll(
            'WITH before AS (SELECT id, "circuitState" FROM integration_connections WHERE id = ? FOR UPDATE)'
            . ' UPDATE integration_connections c SET "failureStreak" = 0, "circuitState" = ?, "circuitOpenedAt" = NULL,'
            . ' "circuitRetryAt" = NULL, "circuitOpenings" = 0'
            . ' FROM before WHERE c.id = before.id AND c.status <> ? AND (c."failureStreak" <> 0 OR c."circuitState" <> ?)'
            . ' RETURNING before."circuitState" AS was, c."connectorKey" AS connector',
            Enum::FETCH_ASSOC,
            [$connectionId, self::CLOSED, ConnectionStatus::DISABLED, self::CLOSED]
        );
        if ($closed !== [] && $closed[0]['was'] !== self::CLOSED) {
            $this->protectionLog->circuit($connectionId, (string) $closed[0]['connector'], (string) $closed[0]['was'], self::CLOSED);
            $this->writeKeys($connectionId, function () use ($connectionId) {
                $this->caps->circuitClosed($connectionId);
                $this->holds->sync([$connectionId]);
            });
        }
    }

    /**
     * The backoff of an opening.
     *
     * @param int $openings How many times the circuit opened since it was last closed, this one included
     * @return int Seconds
     */
    public static function backoffSeconds(int $openings): int
    {
        $exponent = max(0, $openings - 1);
        if ($exponent >= 11) {
            // 60 × 2^11 is past a day already; also keeps the shift from overflowing.
            return self::MAX_BACKOFF_SECONDS;
        }

        return min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** $exponent));
    }

    /**
     * Open the circuit (again) and hold the connection's key until its retry time.
     *
     * @param string $connectionId
     * @param int    $openings
     * @param string $connector The connector key, for the transition line
     * @param string $from      The circuit's state before
     * @return void
     */
    private function open(string $connectionId, int $openings, string $connector, string $from): void
    {
        $this->db->execute(
            'UPDATE integration_connections SET "circuitState" = ?,'
            . ' "circuitOpenedAt" = CASE WHEN "circuitState" = ? THEN "circuitOpenedAt" ELSE ' . self::NOW . ' END,'
            . ' "circuitRetryAt" = ' . self::NOW . ' + make_interval(secs => CAST(? AS int)),'
            . ' "circuitOpenings" = CAST(? AS int) WHERE id = ?',
            [self::OPEN, self::OPEN, self::backoffSeconds($openings), $openings, $connectionId]
        );
        if ($from !== self::OPEN) {
            $this->protectionLog->circuit($connectionId, $connector, $from, self::OPEN);
        }
        $this->writeKeys($connectionId, function () use ($connectionId) {
            $this->caps->circuitOpened($connectionId);
            $this->holds->sync([$connectionId]);
        });
    }

    /**
     * Disable the connection (once: only a connection that is not disabled yet changes) and tell its admins. The
     * circuit stays as it is, so the key stays held until an admin re-enables it after a successful test.
     *
     * @param string      $connectionId
     * @param int         $failures
     * @param string|null $lastError
     * @param string      $connector The connector key, for the transition line
     * @param string      $from      The circuit's state before
     * @return void
     */
    private function disable(string $connectionId, int $failures, ?string $lastError, string $connector, string $from): void
    {
        $changed = false;
        // The status change and the notice share one savepoint: a failed notice undoes the disable, so the next
        // failure retries both and the admins are never left untold.
        $this->writeKeys($connectionId, function () use ($connectionId, $failures, $lastError, &$changed) {
            $changed = (bool) $this->db->fetchOne(
                'UPDATE integration_connections SET status = ?, "disabledReason" = ?, "disabledAt" = ' . self::NOW . ','
                . ' "dateModified" = ' . self::NOW . ' WHERE id = ? AND deleted = false AND status <> ? RETURNING id',
                Enum::FETCH_ASSOC,
                [ConnectionStatus::DISABLED, self::DISABLED_BY_CIRCUIT, $connectionId, ConnectionStatus::DISABLED]
            );
            if ($changed) {
                try {
                    $this->notice->send($connectionId, $failures, $lastError);
                } catch (\Throwable $error) {
                    $changed = false; // writeKeys rolls the disable back, so it did not happen
                    throw $error;
                }
            }
        });
        if ($changed) {
            $this->protectionLog->circuit($connectionId, $connector, $from, ConnectionStatus::DISABLED);
            $this->writeKeys($connectionId, function () use ($connectionId) {
                $this->holds->sync([$connectionId]);
            });
        }
    }

    /**
     * Write the connection key's cap and hold in a savepoint; a failure is logged and rolled back alone.
     *
     * @param string   $connectionId
     * @param callable $write
     * @return void
     */
    private function writeKeys(string $connectionId, callable $write): void
    {
        $this->db->execute('SAVEPOINT ' . self::SAVEPOINT);
        try {
            $write();
        } catch (\Throwable $error) {
            $this->db->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            $this->logFailedKeys($connectionId, $error);
        }
        $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
    }

    /**
     * @param string     $connectionId
     * @param \Throwable $error
     * @return void
     */
    private function logFailedKeys(string $connectionId, \Throwable $error): void
    {
        global $logger;

        $target = $this->logger ?? $logger;
        if ($target instanceof LoggerInterface) {
            $target->error('circuit key or notice write failed', ['connection_id' => $connectionId, 'error' => $error->getMessage()]);
        }
    }
}
