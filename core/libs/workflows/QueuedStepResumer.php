<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Telemetry\CurrentTrace;
use Gaia\MVC\Models\Workflowrunstep;

/**
 * Resumes a waiting run by queueing a workflow.resume job (Runtime D-008) in
 * the caller's transaction, so the answer and the job commit together; the
 * run goes on in a worker (WorkflowResumeJob), never in the caller's request.
 * The job is keyed by the step id: a second answer while the first is queued
 * queues nothing, and one queued later finds the step answered and does
 * nothing. It shares the run's concurrency key (WorkflowStepQueue), so it
 * takes its turn with the run's step jobs.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class QueuedStepResumer implements WaitingStepResumer
{
    /**
     * The lane resumes run on: they write only Gaia's own rows.
     */
    public const LANE = SideEffectClass::LANE_INTERNAL;

    /**
     * @var JobQueue|null Built on first use, on Gaia's shared `db`.
     */
    private $jobs;

    /**
     * @param JobQueue|null $jobs Queues on Gaia's shared `db`, the connection of the caller's transaction.
     */
    public function __construct(?JobQueue $jobs = null)
    {
        $this->jobs = $jobs;
    }

    /**
     * {@inheritdoc}
     *
     * Queues in the caller's open transaction (see ActorSteps::settle), or in
     * one of its own when none is open.
     */
    public function resume($stepId, $port, array $outputs, $externalMs = null)
    {
        $payload = ['stepId' => (string) $stepId, 'port' => (string) $port, 'outputs' => $outputs];
        $this->queue($stepId, self::timed($payload, $externalMs));
    }

    /**
     * Resumes the waiting step with a failure (a connector action's dead call, Workflows D-015): the resume takes the
     * step's `error:<class>` port, else `error`, else fails the run, as a step that fails when it is taken does
     * (Workflows D-008). Queued as resume() queues.
     *
     * @param  string $stepId
     * @param  string $class   The failure's class (ErrorPorts)
     * @param  string $message
     * @param  int|null $externalMs The time the connector call took, when known (Workflows D-013).
     * @return void
     */
    public function fail($stepId, $class, $message, $externalMs = null)
    {
        $this->queue($stepId, self::timed([
            'stepId' => (string) $stepId,
            WorkflowResumeJob::FAILURE => ['class' => (string) $class, 'message' => (string) $message],
        ], $externalMs));
    }

    /**
     * @param  array    $payload
     * @param  int|null $externalMs
     * @return array The payload with the connector call's time, when there is one.
     */
    private static function timed(array $payload, $externalMs)
    {
        if ($externalMs !== null) {
            $payload[WorkflowResumeJob::EXTERNAL_MS] = (int) $externalMs;
        }

        return $payload;
    }

    /**
     * Queues the resume job in the caller's open transaction, or in one of its own when none is open.
     *
     * @param  string $stepId
     * @param  array  $payload
     * @return void
     */
    private function queue($stepId, array $payload)
    {
        $job = new NewJob(
            self::LANE,
            WorkflowResumeJob::KIND,
            $payload,
            [
                'idempotencyKey' => (string) $stepId,
                'stepId' => (string) $stepId,
                'concurrencyKey' => self::concurrencyKey($stepId),
                'traceparent' => RunTrace::of(self::runOf($stepId), self::traceparent()),
            ]
        );
        $db = \Phalcon\Di\Di::getDefault()->getShared('db');
        if ($db->isUnderTransaction()) {
            $this->jobs()->enqueue($job);
            return;
        }
        $db->begin();
        try {
            $this->jobs()->enqueue($job);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * The concurrency key of the step's run; null when the step is not journaled.
     *
     * @param  string $stepId
     * @return string|null
     */
    private static function concurrencyKey($stepId)
    {
        $runId = self::runOf($stepId);

        return $runId === null ? null : WorkflowStepQueue::concurrencyKey($runId);
    }

    /**
     * @param  string $stepId
     * @return string|null The run the step belongs to.
     */
    private static function runOf($stepId)
    {
        $step = Workflowrunstep::findFirst([
            'columns' => 'runId',
            'conditions' => 'id = :id:',
            'bind' => ['id' => (string) $stepId],
        ]);

        return $step ? (string) $step->runId : null;
    }

    /**
     * @return JobQueue
     */
    private function jobs()
    {
        if ($this->jobs === null) {
            $this->jobs = new PostgresJobQueue(\Phalcon\Di\Di::getDefault()->getShared('db'), RuntimeConfig::fromSettings());
        }

        return $this->jobs;
    }

    /**
     * The request's traceparent, or null; tracing never fails the answer.
     *
     * @return string|null
     */
    private static function traceparent()
    {
        try {
            $context = CurrentTrace::get();
            $traceparent = $context === null ? null : $context->traceparent();
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($traceparent) && $traceparent !== '' && strlen($traceparent) <= 55 ? $traceparent : null;
    }
}
