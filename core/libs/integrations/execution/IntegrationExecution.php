<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Capacity\CostProfiles;
use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\IntegrationLog;
use Gaia\Libraries\Integrations\Links\LinkConflict;
use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Integrations\Links\OperationLinks;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\RateLimitScoped;
use Gaia\Libraries\Integrations\RemoteResponse;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Gaia\Libraries\Workflows\StepTimeoutError;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Runs one attempt of an integration.execute job (Integrations D-006): calls a connection's operation and records the
 * call.
 *
 * - Defers, without a call, a job whose connection an admin paused or disabled or whose circuit is open and not yet
 *   due (D-009): the worker holds the connection's key and gives the job back to the queue.
 * - Refuses, as non-retryable, a payload that names no call, a connection that does not exist or needs attention, a
 *   connector or operation the registry does not know, and a step to resume when no resumer is wired.
 * - Takes a token from the connector's rate-limit bucket first (D-011), committed at once on the buckets' own
 *   connection; with none the job is retried when the next is due, uncounted.
 * - A call that returns (output or a declared business outcome) writes its delivery, resets the connection's failure
 *   streak (closing its circuit), counts it on the connection's adaptive cap (D-012) and resumes the waiting step,
 *   all in the job's transaction.
 * - A call that fails throws the runtime's job error of the connector's class, so the runtime retries it (with backoff,
 *   or after Retry-After) or makes it dead. Its delivery, and for needs attention the connection's mark, are written
 *   after the rollback (JobContext::afterFailure), with the circuit breaker's count of a failure that is not
 *   rate-limited and, for a rate-limited or slow one on a closed circuit, the halving of the connection's adaptive
 *   cap (D-012). Once the job is dead, the waiting step is resumed with the failure:
 *   its runtime class, or `timeout` when the last attempt ran out of time.
 * - Links (D-014): a creates call for a Gaia record already linked to a remote record of its type ends, without a
 *   call, in the business outcome already_linked with the link's remote id, key and URL as output; a successful create
 *   links the record to the remote id its output carries, in the job's transaction (an output without one fails
 *   non-retryable, after the call). A targets call without a remoteId in its input gets the link's; with no link it
 *   ends in not_linked when the operation declares it, else fails non-retryable, without a call. A call answered
 *   from the link writes no delivery and does not count on the circuit, bucket or adaptive cap.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationExecution
{
    /**
     * The most a kept remote request id may be, in bytes, so it fits its 255-character column with the truncation mark.
     */
    private const REQUEST_ID_BYTES = 240;

    private AdapterInterface $db;
    private ConnectorRegistry $registry;
    private ?ExecuteStepResumer $resumer;
    private ConnectionCredentials $credentials;
    private ConnectionHealth $connections;
    private DeliveryLog $deliveries;
    private IntegrationLog $log;
    private CircuitBreaker $circuit;
    private ConnectionKeyHolds $holds;
    private RateBuckets $buckets;
    private ProtectionLog $protectionLog;
    private AdaptiveConcurrency $adaptive;
    private OperationLinks $links;

    /**
     * @param AdapterInterface $db The job's connection
     * @param ConnectorRegistry $registry
     * @param ExecuteStepResumer|null $resumer Resumes the waiting step (the handler wires ConnectorStepResumer); a
     *                                         job with a step is refused without one
     * @param ConnectionCredentials|null $credentials
     * @param ConnectionHealth|null $connections
     * @param DeliveryLog|null $deliveries
     * @param IntegrationLog|null $log Writes the integration.call line of each attempt
     * @param CircuitBreaker|null $circuit Defaults to the breaker on $db
     * @param ConnectionKeyHolds|null $holds Decides when a job waits; defaults to holds on $db
     * @param RateBuckets|null $buckets Paces calls to the connector's declared limit; defaults to buckets on a
     *                               connection of their own (RateBuckets::onOwnConnection)
     * @param ProtectionLog|null $protectionLog Writes the ratelimit.wait line of a call that waits for its bucket
     * @param AdaptiveConcurrency|null $adaptive Adapts the connection's cap to each call; defaults to one on $db
     * @param OperationLinks|null $links Reads and writes the links of creates and targets calls; defaults to one on $db
     */
    public function __construct(
        AdapterInterface $db,
        ConnectorRegistry $registry,
        ?ExecuteStepResumer $resumer = null,
        ?ConnectionCredentials $credentials = null,
        ?ConnectionHealth $connections = null,
        ?DeliveryLog $deliveries = null,
        ?IntegrationLog $log = null,
        ?CircuitBreaker $circuit = null,
        ?ConnectionKeyHolds $holds = null,
        ?RateBuckets $buckets = null,
        ?ProtectionLog $protectionLog = null,
        ?AdaptiveConcurrency $adaptive = null,
        ?OperationLinks $links = null
    ) {
        $this->protectionLog = $protectionLog ?? new ProtectionLog();
        $this->db = $db;
        $this->registry = $registry;
        $this->resumer = $resumer;
        $this->credentials = $credentials ?? new ConnectionCredentials();
        $this->connections = $connections ?? new ConnectionHealth($db);
        $this->deliveries = $deliveries ?? new DeliveryLog($db);
        $this->log = $log ?? new IntegrationLog();
        $this->circuit = $circuit ?? new CircuitBreaker($db);
        $queue = new PostgresJobQueue($db, RuntimeConfig::fromSettings());
        $this->holds = $holds ?? new ConnectionKeyHolds($db, $queue);
        $this->buckets = $buckets ?? RateBuckets::onOwnConnection();
        $this->adaptive = $adaptive ?? new AdaptiveConcurrency($queue, new CostProfiles($db));
        $this->links = $links ?? new OperationLinks(new LinkStore($db));
    }

    /**
     * @param Job $job
     * @param JobContext $context
     * @return void
     * @throws \Throwable The attempt's failure, for the runtime to retry or make dead
     */
    public function run(Job $job, JobContext $context): void
    {
        $request = ExecuteRequest::fromPayload($job->payload());
        if ($request->stepId() !== null && $this->resumer === null) {
            throw new NonRetryableJobError(
                'An ' . IntegrationExecuteJob::KIND . ' job names a step to resume, but no step resumer is wired.'
            );
        }
        // A job of a cancelled run makes no call.
        if ($context->cancelled()) {
            return;
        }
        try {
            $this->call($job, $context, $request);
        } catch (JobDeferred $deferred) {
            // Not a failure: the job waits queued and resumes nothing.
            throw $deferred;
        } catch (\Throwable $error) {
            if ($request->stepId() !== null) {
                $timedOut = self::timedOut($error);
                $context->afterFailure(function (JobFailure $failure) use ($request, $timedOut) {
                    $this->resumeFailed($request, $failure, $timedOut);
                });
            }
            throw $error;
        }
    }

    /**
     * @param Job $job
     * @param JobContext $context
     * @param ExecuteRequest $request
     * @return void
     */
    private function call(Job $job, JobContext $context, ExecuteRequest $request): void
    {
        $row = $this->connections->find($request->connectionId());
        if ($row === null) {
            throw new NonRetryableJobError("Integration connection {$request->connectionId()} does not exist.");
        }
        $deferral = $this->holds->deferral($row);
        if ($deferral !== null) {
            throw $deferral;
        }
        if ($row['status'] !== ConnectionStatus::ACTIVE) {
            throw new NonRetryableJobError(
                "Integration connection {$request->connectionId()} is {$row['status']}, not " . ConnectionStatus::ACTIVE . '.'
            );
        }
        try {
            $connector = $this->registry->get((string) $row['connectorKey'], (string) $row['connectorVersion']);
            $operation = $this->registry->operation(
                (string) $row['connectorKey'],
                (string) $row['connectorVersion'],
                $request->operation()
            );
        } catch (ConnectorNotFound $notFound) {
            throw new NonRetryableJobError($notFound->getMessage(), 0, $notFound);
        }
        list($answer, $input) = $this->resolveLink($request, $operation);
        if ($answer !== null) {
            if ($request->stepId() !== null) {
                $this->resumer->resume($request->stepId(), ExecuteResult::of($answer));
            }

            return;
        }
        $subject = $request->subject();
        $linksCreate = $subject !== null && $operation->link() !== null && $operation->link()->isCreates();
        try {
            $secrets = $this->credentials->open($row['credentials']);
        } catch (\RuntimeException $sealed) {
            throw new NonRetryableJobError(
                "The credentials of integration connection {$request->connectionId()} cannot be opened.",
                0,
                $sealed
            );
        }
        $connection = new ConnectorConnection(
            $request->connectionId(),
            ConnectionCredentials::decode($row['config']) ?? [],
            $secrets
        );
        $this->pace($connector, $connection);
        $text = new DeliveryText(array_values($secrets));
        $delivery = [
            'connectionId' => $request->connectionId(),
            'jobId' => $job->id(),
            'stepId' => $request->stepId(),
            'attempt' => $job->attempt(),
            'operation' => $request->operation(),
        ];

        $started = microtime(true);
        try {
            $result = $connector->execute(
                $request->operation(),
                $input,
                new ExecutionContext($connection, $request->idempotencyKey(), $job->traceparent())
            );
            if ($result->isBusinessOutcome() && !$operation->declaresOutcome((string) $result->businessOutcome())) {
                throw ConnectorError::nonRetryable(
                    "Operation {$request->operation()} returned the business outcome {$result->businessOutcome()},"
                    . ' which it does not declare.'
                );
            }
            if ($linksCreate && !$result->isBusinessOutcome() && OperationLinks::createdId($result->output()) === null) {
                throw ConnectorError::nonRetryable(
                    "Operation {$request->operation()} created a {$operation->link()->remoteType()} but returned no"
                    . ' usable ' . OperationLink::REMOTE_ID . ', so it cannot be linked.'
                );
            }
        } catch (\Throwable $error) {
            $durationMs = self::since($started);
            $this->logCall($job, $request, $row, $durationMs, $error, null);
            throw $this->failed(
                $context,
                $request,
                $delivery + ['durationMs' => $durationMs],
                $text,
                $error,
                $connector->limits(),
                (string) $row['connectorKey'],
                $row['circuitState'] === CircuitBreaker::CLOSED
            );
        }

        $durationMs = self::since($started);
        $execute = ExecuteResult::of($result)->withDurationMs($durationMs);
        $this->deliveries->record($delivery + self::response($result->response(), $text) + [
            'durationMs' => $durationMs,
            'outcome' => $execute->kind(),
            'businessOutcome' => $execute->businessOutcome(),
        ]);
        if ($linksCreate && !$result->isBusinessOutcome()) {
            $this->recordLink($request, $row, $operation, $result);
        }
        $this->circuit->succeeded($request->connectionId());
        $this->adaptive->returned(
            $request->connectionId(),
            (string) $row['connectorKey'],
            $request->operation(),
            $durationMs
        );
        if ($request->stepId() !== null) {
            $this->resumer->resume($request->stepId(), $execute);
        }
        // Last, so an attempt rolled back by a failed write above is not counted as a good call and then again on retry.
        $this->logCall($job, $request, $row, $durationMs, null, $result->response());
    }

    /**
     * Apply the operation's link role before the call (D-014).
     *
     * @param ExecuteRequest $request
     * @param OperationDescriptor $operation
     * @return array [OperationResult|null: the call's answer when the link settles it without a call, array: the input
     *               to call with]
     * @throws NonRetryableJobError When a targets call has no remoteId and no link, and does not declare not_linked
     */
    private function resolveLink(ExecuteRequest $request, OperationDescriptor $operation): array
    {
        $link = $operation->link();
        $input = $request->input();
        $subject = $request->subject();
        if ($link === null || ($link->isTargets() && !OperationLinks::needsTarget($operation, $input))) {
            return [null, $input];
        }
        if ($link->isCreates() && $subject === null) {
            return [null, $input];
        }
        $linked = $this->links->find($request->connectionId(), $operation, $subject);
        if ($link->isCreates()) {
            return $linked === null
                ? [null, $input]
                : [OperationResult::outcome(OperationLink::ALREADY_LINKED, OperationLinks::output($linked)), $input];
        }
        if ($linked !== null) {
            return [null, OperationLinks::withTarget($input, $linked)];
        }
        if ($operation->declaresOutcome(OperationLink::NOT_LINKED)) {
            return [OperationResult::outcome(OperationLink::NOT_LINKED), $input];
        }
        throw new NonRetryableJobError(OperationLinks::missingTarget($request->operation(), $link, $subject));
    }

    /**
     * Link the call's record to the remote record its create returned, in the job's transaction (D-014).
     *
     * @param ExecuteRequest $request
     * @param array $row The connection row
     * @param OperationDescriptor $operation
     * @param OperationResult $result
     * @return void
     * @throws NonRetryableJobError When the remote record is linked to another Gaia record of the connection
     */
    private function recordLink(ExecuteRequest $request, array $row, OperationDescriptor $operation, OperationResult $result): void
    {
        try {
            $this->links->record(
                $request->connectionId(),
                (string) $row['workspaceId'],
                $operation,
                $request->subject(),
                $result->output()
            );
        } catch (LinkConflict $conflict) {
            // A retry would create the remote record again.
            throw new NonRetryableJobError($conflict->getMessage(), 0, $conflict);
        }
    }

    /**
     * Take a token from the connector's rate-limit bucket (D-011); with none, the job is retried when the next one is
     * due, as a 429 with that Retry-After (never sooner than the kind's retry base, Runtime D-003): no call, no
     * delivery, not counted on the circuit, and a waiting step is not resumed. A connector without a declared limit is
     * not paced.
     *
     * @param Connector $connector
     * @param ConnectorConnection $connection
     * @return void
     * @throws RateLimitedJobError When the bucket is empty
     */
    private function pace(Connector $connector, ConnectorConnection $connection): void
    {
        $limit = $connector->limits()->rateLimit();
        if ($limit === null) {
            return;
        }
        $wait = $this->buckets->take(self::bucketKey($connector, $connection), $limit);
        if ($wait !== null) {
            $this->protectionLog->rateLimitWait($connector->describe()->key(), $connection->id(), (string) $wait);
            throw new RateLimitedJobError('The connector\'s rate limit is reached; the next call is due in ' . $wait . ' s.', (string) $wait);
        }
    }

    /**
     * The bucket a connection's calls draw from: the connector's remote account when it names one, else the connection.
     *
     * @param Connector $connector
     * @param ConnectorConnection $connection
     * @return string
     */
    private static function bucketKey(Connector $connector, ConnectorConnection $connection): string
    {
        $key = $connector instanceof RateLimitScoped ? $connector->rateLimitKey($connection) : null;

        return $key !== null && $key !== '' ? $key : 'connection:' . $connection->id();
    }

    /**
     * Write the call's telemetry line.
     *
     * @param Job $job
     * @param ExecuteRequest $request
     * @param array $row The connection row
     * @param int $durationMs
     * @param \Throwable|null $error The failure, when the call failed
     * @param RemoteResponse|null $response The answer of a call that returned
     * @return void
     */
    private function logCall(
        Job $job,
        ExecuteRequest $request,
        array $row,
        int $durationMs,
        ?\Throwable $error,
        ?RemoteResponse $response
    ): void {
        $connectorError = $error instanceof ConnectorError ? $error : null;
        if ($error === null) {
            $outcome = IntegrationLog::OUTCOME_OK;
        } elseif (self::timedOut($error)) {
            $outcome = ExecuteResult::TIMEOUT;
        } elseif ($connectorError !== null) {
            $outcome = $connectorError->errorClass();
        } else {
            $outcome = $error instanceof JobError ? $error->errorClass() : JobError::RETRYABLE;
        }
        if ($connectorError !== null) {
            $response = $connectorError->response();
        }
        $status = $response !== null ? $response->httpStatus() : null;
        $this->log->call(
            (string) $row['connectorKey'],
            $request->operation(),
            $request->connectionId(),
            $outcome,
            $durationMs,
            $status ?? ($connectorError !== null ? $connectorError->httpStatus() : null),
            $connectorError !== null ? $connectorError->retryAfter() : null,
            $job->traceId()
        );
    }

    /**
     * Keep the failed call's delivery, count the failure on the circuit unless it was rate-limited, halve the
     * connection's adaptive cap when it was rate-limited or slow, and mark the connection when the call needs
     * attention, once the attempt is rolled back.
     *
     * @param JobContext $context
     * @param ExecuteRequest $request
     * @param array $delivery The delivery's columns so far
     * @param DeliveryText $text
     * @param \Throwable $error
     * @param ConnectorLimits $limits The connector's limits, for the circuit's threshold
     * @param string $connectorKey The connection's connector, for its operation's cost profile
     * @param bool $circuitClosed Whether the connection's circuit was closed when the call started; a probe of an open
     *                            circuit runs under the circuit's cap of 1, so it is not judged on the adaptive cap
     * @return \Throwable What to throw: the runtime's job error of the failure's class, with the masked message
     */
    private function failed(
        JobContext $context,
        ExecuteRequest $request,
        array $delivery,
        DeliveryText $text,
        \Throwable $error,
        ConnectorLimits $limits,
        string $connectorKey,
        bool $circuitClosed
    ): \Throwable {
        $connectorError = $error instanceof ConnectorError ? $error : null;
        $message = $text->mask($error->getMessage()) ?? get_class($error);
        $delivery += self::response($connectorError === null ? null : $connectorError->response(), $text) + [
            'outcome' => ExecuteResult::FAILED,
            'error' => $message,
        ];
        $needsAttention = $connectorError !== null && $connectorError->errorClass() === JobError::NEEDS_ATTENTION;
        $context->afterFailure(function (JobFailure $failure) use (
            $delivery,
            $needsAttention,
            $request,
            $limits,
            $connectorKey,
            $circuitClosed
        ) {
            $this->inTransaction(function () use (
                $delivery,
                $needsAttention,
                $request,
                $failure,
                $limits,
                $connectorKey,
                $circuitClosed
            ) {
                $this->deliveries->record($delivery + ['errorClass' => $failure->errorClass()]);
                // Before the circuit counts it: a failure that opens the circuit sets the cap to 1, which the
                // halving must not start from.
                if ($circuitClosed) {
                    $this->adaptive->failed(
                        $request->connectionId(),
                        $connectorKey,
                        $request->operation(),
                        (int) $delivery['durationMs'],
                        $failure->errorClass() === JobError::RATE_LIMITED
                            || (int) ($delivery['httpStatus'] ?? 0) === 429
                    );
                }
                if ($failure->errorClass() !== JobError::RATE_LIMITED) {
                    $this->circuit->failed($request->connectionId(), $limits, $delivery['error'] ?? null);
                }
                if ($needsAttention) {
                    $this->connections->needsAttention($request->connectionId());
                }
            });
        });

        // The runtime keeps the message on the job, logs it and hands it to the step: thrown masked, so a secret the
        // remote echoed never leaves the delivery's masking. Any other throwable is retryable, as the runtime treats it.
        if ($connectorError !== null) {
            return $connectorError->withMessage($message)->toJobError();
        }

        return $error instanceof JobError ? $error : new RetryableJobError($message);
    }

    /**
     * Resume the waiting step with the failure once the job is dead.
     *
     * @param ExecuteRequest $request
     * @param JobFailure $failure
     * @param bool $timedOut Whether the attempt ran out of time: the step reads the class `timeout` (Workflows D-008)
     * @return void
     */
    private function resumeFailed(ExecuteRequest $request, JobFailure $failure, bool $timedOut): void
    {
        if (!$failure->isDead()) {
            return;
        }
        $result = ExecuteResult::failed(
            $timedOut ? ExecuteResult::TIMEOUT : $failure->errorClass(),
            (string) (new DeliveryText([]))->mask($failure->error())
        );
        $this->inTransaction(function () use ($request, $result) {
            $this->resumer->resume((string) $request->stepId(), $result);
        });
    }

    /**
     * Whether the failure is a call that ran out of time (a StepTimeoutError, such as the guarded HTTP client's
     * HttpTimeoutError, anywhere in its chain of causes).
     *
     * @param \Throwable $error
     * @return bool
     */
    private static function timedOut(\Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof StepTimeoutError) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param callable $work
     * @return void
     */
    private function inTransaction(callable $work): void
    {
        $this->db->begin();
        try {
            $work();
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    /**
     * @param RemoteResponse|null $response
     * @param DeliveryText $text
     * @return array The delivery's response columns
     */
    private static function response(?RemoteResponse $response, DeliveryText $text): array
    {
        if ($response === null) {
            return [];
        }

        return [
            'httpStatus' => $response->httpStatus(),
            'remoteRequestId' => $text->mask($response->requestId(), self::REQUEST_ID_BYTES),
            'responseExcerpt' => $text->mask($response->body()),
        ];
    }

    /**
     * @param float $started
     * @return int Milliseconds since
     */
    private static function since(float $started): int
    {
        return max(0, (int) round((microtime(true) - $started) * 1000));
    }
}
