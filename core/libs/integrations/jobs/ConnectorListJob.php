<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\OptionListStatus;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * A job that fills a stored list row the workflow editor waits for with one read-only connector call: a field's choices
 * (OptionListJob, Integrations D-026) or a trigger's custom fields (FieldListJob, D-029). `queue` adds the job of a
 * stored row on the external lane, keyed by the row's id so it is queued once and by `<prefix><connectionId>`, so these
 * calls are capped on their own and never wait behind the connection's executes and tests (`connection:<id>`); the
 * caller does it inside the transaction that saves the row. `run` takes a `pending` row, refuses a connection that is
 * not `active` without calling the remote, decrypts the credentials, lets the subclass call the connector and stores
 * `done` with the columns it returns, or `failed` with `<error class>: <message>`. The editor waits for the row, so a
 * failure is stored at once: an unexpected error is never retried, and a retryable or rate-limited connector error
 * propagates for one retry only when this is the job's first try and the retry can start within RETRY_WITHIN_SECONDS of
 * the row's creation (a rate limit's Retry-After counted); otherwise it is stored as failed, with the Retry-After in the
 * message. The user retries from the editor. A row no longer `pending` is left alone. The stored error never holds a
 * credential value. Whatever else ends the job dead (storing the result throws, the database goes away), the worker's
 * after-failure call stores the row, if still `pending`, as `failed` with `The list job failed: <error class>: <message>`,
 * so the editor never waits on a row whose job is gone (Integrations D-026, D-029).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
abstract class ConnectorListJob
{
    public const LANE = 'external';
    public const PRIORITY = 10;

    /**
     * The attempts of one job: the first and at most one retry.
     */
    public const MAX_ATTEMPTS = 2;

    /**
     * The latest a retry may start, in seconds after the row was created: with the short timeout of a list call
     * (ConnectorLimits::FIELD_OPTIONS_TIMEOUT_SECONDS) a one-call list then finishes within about 15 s.
     */
    public const RETRY_WITHIN_SECONDS = 5;

    /**
     * The job's own backoff (its payload's `retry` entry): a retry waits at most this long, and a rate limit at least
     * this long, so retryFits judges the start the failure policy will actually pick.
     */
    public const RETRY_BACKOFF_SECONDS = 1;

    /**
     * The start of the error a row gets when its job ended dead without storing it.
     */
    public const JOB_FAILED = 'The list job failed: ';

    private AdapterInterface $db;
    private JobQueue $jobs;
    private ?ConnectorRegistry $registry;
    private ?SettingsCipher $cipher;

    /**
     * @param AdapterInterface       $db
     * @param JobQueue               $jobs
     * @param ConnectorRegistry|null $registry The registry file when null.
     * @param SettingsCipher|null    $cipher   The configured key when null.
     */
    public function __construct(AdapterInterface $db, JobQueue $jobs, ?ConnectorRegistry $registry = null, ?SettingsCipher $cipher = null)
    {
        $this->db = $db;
        $this->jobs = $jobs;
        $this->registry = $registry;
        $this->cipher = $cipher;
    }

    /**
     * The job kind.
     *
     * @return string
     */
    abstract protected function kind(): string;

    /**
     * The concurrency key prefix of the kind's jobs; config/runtime.php caps it.
     *
     * @return string
     */
    abstract protected function concurrencyPrefix(): string;

    /**
     * The table of the list rows.
     *
     * @return string
     */
    abstract protected function table(): string;

    /**
     * The request columns of a row the call needs, unquoted (the job quotes them).
     *
     * @return string[]
     */
    abstract protected function requestColumns(): array;

    /**
     * Call the connector for the row and return what `done` stores.
     *
     * @param  Connector           $connector
     * @param  ConnectorConnection $connection
     * @param  array               $list The row's request columns
     * @return array<string, mixed> Column (unquoted) => value to store with `done`
     * @throws CapabilityMissing When the connector does not have the capability; the row fails with its message
     * @throws ConnectorError When the remote refused or could not be reached
     */
    abstract protected function fetch(Connector $connector, ConnectorConnection $connection, array $list);

    /**
     * @param  string $listId
     * @param  string $connectionId
     * @return void
     */
    public function queue($listId, $connectionId)
    {
        $retry = ['baseSeconds' => self::RETRY_BACKOFF_SECONDS, 'maxBackoffSeconds' => self::RETRY_BACKOFF_SECONDS];
        $this->jobs->enqueue(new NewJob(self::LANE, $this->kind(), ['listId' => (string) $listId, 'retry' => $retry], [
            'priority' => self::PRIORITY,
            'idempotencyKey' => $this->kind() . ':' . $listId,
            'concurrencyKey' => $this->concurrencyPrefix() . $connectionId,
            'maxAttempts' => self::MAX_ATTEMPTS,
        ]));
    }

    /**
     * @param  array $payload listId.
     * @param  bool  $retried Whether an earlier try of this job failed already (Job::failedBefore).
     * @param  JobContext|null $context The worker's context: when given, a dead job fails a row still `pending`.
     * @return bool Whether a list was run.
     * @throws NonRetryableJobError When the payload names no list.
     * @throws JobError When the connector failed in a way the job retries once.
     */
    public function run(array $payload, $retried = false, ?JobContext $context = null)
    {
        $id = isset($payload['listId']) && is_string($payload['listId']) ? $payload['listId'] : '';
        if ($id === '') {
            throw new NonRetryableJobError('An ' . $this->kind() . ' job needs a listId.');
        }
        $secrets = [];
        if ($context !== null) {
            $this->failWhenDead($context, $id, $secrets);
        }
        $columns = array_merge(['id', 'connectionId'], $this->requestColumns(), ['status', 'dateCreated']);
        $list = $this->db->fetchOne(
            'SELECT ' . implode(', ', array_map([$this, 'quoted'], $columns)) . ' FROM ' . $this->table()
            . ' WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$id]
        );
        if (!$list || $list['status'] !== OptionListStatus::PENDING) {
            return false;
        }
        $connection = $this->db->fetchOne(
            'SELECT id, "connectorKey", "connectorVersion", config, credentials, status FROM integration_connections'
            . ' WHERE id = ? AND deleted = false',
            Enum::FETCH_ASSOC,
            [$list['connectionId']]
        );
        if (!$connection) {
            return $this->fail($id, 'The connection no longer exists.');
        }
        if ($connection['status'] !== ConnectionStatus::ACTIVE) {
            return $this->fail($id, 'The connection is ' . $connection['status'] . ', not active; the remote was not called.');
        }
        try {
            $secrets = $this->secrets($connection['credentials']);
        } catch (\RuntimeException $unreadable) {
            return $this->fail($id, 'The stored credentials could not be read.');
        }

        try {
            $connector = $this->registry()->get($connection['connectorKey'], $connection['connectorVersion']);
            $result = $this->fetch(
                $connector,
                new ConnectorConnection((string) $connection['id'], ConnectionCredentials::decode($connection['config']) ?? [], $secrets),
                $list
            );
        } catch (ConnectorNotFound $missing) {
            return $this->fail($id, 'The connector of this connection is not registered.');
        } catch (CapabilityMissing $incapable) {
            return $this->fail($id, $incapable->getMessage());
        } catch (ConnectorError $error) {
            $message = $error->errorClass() . ': ' . $this->redacted($error->getMessage(), $secrets);
            if ($error->errorClass() !== JobError::RETRYABLE && $error->errorClass() !== JobError::RATE_LIMITED) {
                return $this->fail($id, $message);
            }
            $retry = $error->toJobError();
            if (!$retried && $this->retryFits($retry, $list['dateCreated'] ?? null)) {
                throw $retry;
            }
            if ($retry instanceof RateLimitedJobError) {
                $message .= ' (Retry-After: ' . $retry->retryAfter() . ')';
            }

            return $this->fail($id, $message);
        } catch (\Throwable $unexpected) {
            return $this->fail($id, 'The connector failed unexpectedly: ' . $this->redacted($unexpected->getMessage(), $secrets));
        }

        $now = gmdate('Y-m-d H:i:s');
        $set = array_map(fn ($column) => $this->quoted($column) . ' = ?', array_keys($result));
        $this->db->execute(
            'UPDATE ' . $this->table() . ' SET status = ?, ' . implode(', ', $set) . ', error = NULL, "finishedAt" = ?,'
            . ' "dateModified" = ? WHERE id = ?',
            array_merge([OptionListStatus::DONE], array_values($result), [$now, $now, $id])
        );

        return true;
    }

    /**
     * Whether the retry the error asks for starts within RETRY_WITHIN_SECONDS of the row's creation: a retryable error
     * is retried within the job's RETRY_BACKOFF_SECONDS, a rate limit when its Retry-After says but not sooner than
     * that backoff (one that cannot be read never fits). A dateCreated that cannot be read counts as now.
     *
     * @param  JobError    $retry
     * @param  string|null $created The row's dateCreated (UTC); unknown counts as now
     * @return bool
     */
    private function retryFits(JobError $retry, $created): bool
    {
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $utc);
        $start = $now->modify('+' . self::RETRY_BACKOFF_SECONDS . ' seconds');
        if ($retry instanceof RateLimitedJobError) {
            $retryAt = $retry->retryAt($now);
            if ($retryAt === null) {
                return false;
            }
            $start = max($retryAt, $start);
        }
        $since = $now;
        if (is_string($created) && $created !== '') {
            try {
                $since = new \DateTimeImmutable($created, $utc);
            } catch (\Exception $unreadable) {
                $since = $now;
            }
        }

        return $start->getTimestamp() - min($since->getTimestamp(), $now->getTimestamp()) <= self::RETRY_WITHIN_SECONDS;
    }

    /**
     * @param  string $id
     * @param  string $error
     * @return bool Always true: the row was run.
     */
    private function fail($id, $error)
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE ' . $this->table() . ' SET status = ?, error = ?, "finishedAt" = ?, "dateModified" = ? WHERE id = ?',
            [OptionListStatus::FAILED, $error, $now, $now, $id]
        );

        return true;
    }

    /**
     * Has the worker fail the row, if still `pending`, once the job ends dead. The secrets are read by reference, so
     * those decrypted before the failure are redacted; a failure before decryption has none to redact.
     *
     * @param  JobContext $context
     * @param  string     $id
     * @param  array      $secrets Secret name => plain value, filled by run() once decrypted.
     * @return void
     */
    private function failWhenDead(JobContext $context, $id, array &$secrets)
    {
        $context->afterFailure(function (JobFailure $failure) use ($id, &$secrets) {
            if ($failure->isDead()) {
                $message = $failure->errorClass() . ': ' . $this->redacted($failure->error(), $secrets);
                $this->failIfPending($id, self::JOB_FAILED . $message);
            }
        });
    }

    /**
     * Fails the row only while it is still `pending`: the after-failure call runs after the rollback, outside the
     * job's row lock, so it must not overwrite a row another attempt stored.
     *
     * @param  string $id
     * @param  string $error
     * @return void
     */
    private function failIfPending($id, $error)
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE ' . $this->table() . ' SET status = ?, error = ?, "finishedAt" = ?, "dateModified" = ?'
            . ' WHERE id = ? AND status = ?',
            [OptionListStatus::FAILED, $error, $now, $now, $id, OptionListStatus::PENDING]
        );
    }

    /**
     * @param  string|null $stored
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
     * @return string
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

    /**
     * A column name quoted for Postgres; only plain names are accepted, as they are concatenated into the SQL.
     *
     * @param  string $column
     * @return string
     * @throws \LogicException When the name is not a plain identifier
     */
    private function quoted($column): string
    {
        if (!is_string($column) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
            throw new \LogicException('Not a column name: ' . var_export($column, true));
        }

        return '"' . $column . '"';
    }

    private function registry(): ConnectorRegistry
    {
        return $this->registry ??= ConnectorRegistry::fromFile();
    }

    private function cipher(): SettingsCipher
    {
        return $this->cipher ??= SettingsCipher::fromConfig();
    }
}
