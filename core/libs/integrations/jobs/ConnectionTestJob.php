<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectionTestStatus;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The `integration.test` job (Integrations D-005, PP-008): a connection test never runs in the request. `queue` adds
 * the job of a stored Integrationconnectiontest on the external lane, keyed by the test's id so it is queued once and
 * by `connection:<id>` for the connector's per-connection concurrency; the caller does it inside the transaction that
 * saves the row. `run` takes a `queued` row, decrypts the connection's credentials, calls the connector's side-effect-free
 * `test` and stores the outcome as `passed` or `failed` with its message and missing scopes. A pass makes a
 * `needs_attention` connection `active` again and clears its failure streak; refused credentials (a connector answer of
 * 401 or 403, or a result with invalid credentials) put an `active` connection in `needs_attention`. A paused or
 * disabled connection keeps the state its admin gave it. A retryable or rate-limited connector error propagates so the
 * job retries; a row no longer `queued` is left alone. The stored message never holds a credential value.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionTestJob
{
    /**
     * The job kind of a connection test.
     */
    public const KIND = 'integration.test';

    /**
     * The lane of a connection test's job: it calls an outside system.
     */
    public const LANE = 'external';

    /**
     * Ahead of the default priority (100), so an admin waiting on the result is served before queued work.
     */
    public const PRIORITY = 10;

    private AdapterInterface $db;
    private JobQueue $jobs;
    private ?ConnectorRegistry $registry;
    private ?SettingsCipher $cipher;

    /**
     * @param AdapterInterface        $db       The connection of the transaction the job runs in or is queued in.
     * @param JobQueue                $jobs     Queues on the same connection.
     * @param ConnectorRegistry|null  $registry The registry file when null.
     * @param SettingsCipher|null     $cipher   The configured key when null.
     */
    public function __construct(
        AdapterInterface $db,
        JobQueue $jobs,
        ?ConnectorRegistry $registry = null,
        ?SettingsCipher $cipher = null
    ) {
        $this->db = $db;
        $this->jobs = $jobs;
        $this->registry = $registry;
        $this->cipher = $cipher;
    }

    /**
     * @param  string $testId
     * @param  string $connectionId
     * @return void
     */
    public function queue($testId, $connectionId)
    {
        $this->jobs->enqueue(new NewJob(self::LANE, self::KIND, ['testId' => (string) $testId], [
            'priority' => self::PRIORITY,
            'idempotencyKey' => self::KIND . ':' . $testId,
            'concurrencyKey' => 'connection:' . $connectionId,
        ]));
    }

    /**
     * @param  array $payload testId.
     * @return bool Whether a test was run.
     * @throws NonRetryableJobError When the payload names no test.
     * @throws JobError When the connector failed in a way the job should retry.
     */
    public function run(array $payload, $lastAttempt = false)
    {
        $id = isset($payload['testId']) && is_string($payload['testId']) ? $payload['testId'] : '';
        if ($id === '') {
            throw new NonRetryableJobError('An integration.test job needs a testId.');
        }
        $test = $this->db->fetchOne(
            'SELECT id, "connectionId", status FROM integration_connection_tests WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$id]
        );
        if (!$test || $test['status'] !== ConnectionTestStatus::QUEUED) {
            return false;
        }
        $connection = $this->db->fetchOne(
            'SELECT id, "connectorKey", "connectorVersion", config, credentials, status FROM integration_connections'
            . ' WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$test['connectionId']]
        );
        if (!$connection) {
            $this->finish($id, ConnectionTestStatus::FAILED, 'The connection no longer exists.');

            return true;
        }

        try {
            $secrets = $this->secrets($connection['credentials']);
        } catch (\RuntimeException $unreadable) {
            $this->finish($id, ConnectionTestStatus::FAILED, 'The stored credentials could not be read.');

            return true;
        }

        try {
            $connector = $this->registry()->get($connection['connectorKey'], $connection['connectorVersion']);
            $result = $connector->test(new ConnectorConnection(
                (string) $connection['id'],
                ConnectionCredentials::decode($connection['config']) ?? [],
                $secrets
            ));
        } catch (ConnectorNotFound $missing) {
            $this->finish($id, ConnectionTestStatus::FAILED, 'The connector of this connection is not registered.');

            return true;
        } catch (ConnectorError $error) {
            if ($error->errorClass() === JobError::RETRYABLE || $error->errorClass() === JobError::RATE_LIMITED) {
                if (!$lastAttempt) {
                    throw $error->toJobError();
                }
                // No retry is left: store the outcome so the test does not stay queued for ever.
                $this->finish($id, ConnectionTestStatus::FAILED, $this->redacted($error->getMessage(), $secrets));

                return true;
            }
            $refused = $error->errorClass() === JobError::NEEDS_ATTENTION
                || in_array($error->httpStatus(), [401, 403], true);
            $this->finish($id, ConnectionTestStatus::FAILED, $this->redacted($error->getMessage(), $secrets));
            if ($refused) {
                $this->setConnection($connection, ConnectionStatus::NEEDS_ATTENTION);
            }

            return true;
        }

        $message = $this->redacted($result->message(), $secrets);
        if ($result->passed()) {
            $this->finish($id, ConnectionTestStatus::PASSED, $message);
            $this->setConnection($connection, ConnectionStatus::ACTIVE, true);

            return true;
        }
        $this->finish($id, ConnectionTestStatus::FAILED, $message, $result->missingScopes());
        if (!$result->credentialsValid()) {
            $this->setConnection($connection, ConnectionStatus::NEEDS_ATTENTION);
        }

        return true;
    }

    /**
     * @param  string $id
     * @param  string $status
     * @param  string $message
     * @param  array  $missingScopes
     * @return void
     */
    private function finish($id, $status, $message, array $missingScopes = [])
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE integration_connection_tests SET status = ?, message = ?, "missingScopes" = ?, "finishedAt" = ?,'
            . ' "dateModified" = ? WHERE id = ?',
            [$status, $message, json_encode(array_values($missingScopes)), $now, $now, $id]
        );
    }

    /**
     * A passed test brings a `needs_attention` connection back to `active` and clears its streak; a failed one
     * flags an `active` connection. A paused or disabled connection is left as its admin set it.
     *
     * @param  array  $connection
     * @param  string $status
     * @param  bool   $clearStreak
     * @return void
     */
    private function setConnection(array $connection, $status, $clearStreak = false)
    {
        $now = gmdate('Y-m-d H:i:s');
        $from = $status === ConnectionStatus::ACTIVE ? ConnectionStatus::NEEDS_ATTENTION : ConnectionStatus::ACTIVE;
        $this->db->execute(
            'UPDATE integration_connections SET status = ?, "dateModified" = ? WHERE id = ? AND status = ?',
            [$status, $now, $connection['id'], $from]
        );
        if ($clearStreak) {
            $this->db->execute(
                'UPDATE integration_connections SET "failureStreak" = 0, "dateModified" = ? WHERE id = ? AND status IN (?, ?)',
                [$now, $connection['id'], ConnectionStatus::ACTIVE, ConnectionStatus::NEEDS_ATTENTION]
            );
        }
    }

    /**
     * @param  string|null $stored The credentials column: a JSON object of name to ciphertext.
     * @return array Secret name => plain value
     * @throws \RuntimeException When a value cannot be decrypted.
     */
    private function secrets($stored): array
    {
        $secrets = [];
        foreach ((ConnectionCredentials::decode($stored) ?? []) as $name => $value) {
            if (is_string($value) && $value !== '') {
                $secrets[(string) $name] = $this->cipher()->decrypt($value);
            }
        }

        return $secrets;
    }

    /**
     * @param  string $message
     * @param  array  $secrets
     * @return string The message with every secret value replaced.
     */
    private function redacted($message, array $secrets): string
    {
        foreach ($secrets as $value) {
            if (strlen($value) >= 4) {
                $message = str_replace($value, '***', $message);
            }
        }

        return $message;
    }

    private function registry(): ConnectorRegistry
    {
        if ($this->registry === null) {
            $this->registry = ConnectorRegistry::fromFile();
        }

        return $this->registry;
    }

    private function cipher(): SettingsCipher
    {
        if ($this->cipher === null) {
            $this->cipher = SettingsCipher::fromConfig();
        }

        return $this->cipher;
    }
}
