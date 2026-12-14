<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues one step of a durable run as a workflow.step job (Runtime D-007):
 * on the lane of the node kind's side-effect class, keyed runId:sequence so a
 * step is queued once while its job is live, for the token (RunTokens) it
 * advances. The jobs of one run share the concurrency key run:<runId>, capped
 * at one leased job in config/runtime.php, so they take their steps one at a
 * time. Used by the step that came before, by a resumed run, by the start of a
 * run and by the recovery of a stuck run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepQueue
{
    /**
     * The prefix of the concurrency key the jobs of one run share.
     */
    public const CONCURRENCY_PREFIX = 'run:';

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var NodeKindCatalog
     */
    private $kinds;

    /**
     * @param JobQueue $jobs Queues on the connection of the caller's transaction.
     */
    public function __construct(JobQueue $jobs)
    {
        $this->jobs = $jobs;
        $this->kinds = new NodeKindCatalog();
    }

    /**
     * Queues the step.
     *
     * @param  string      $kind        The node's kind, which picks the lane.
     * @param  string      $runId
     * @param  string      $nodeId
     * @param  int         $sequence
     * @param  int         $first       The sequence the walk started at (see WorkflowStepJob).
     * @param  string|null $traceparent
     * @param  string|null $tokenId     The token the step advances.
     * @param  array       $config      The node's config, whose `retry` sets the job's own retry policy (StepRetryPolicy).
     * @return void
     * @throws \InvalidArgumentException When the kind is unknown.
     */
    public function queue($kind, $runId, $nodeId, $sequence, $first, $traceparent = null, $tokenId = null, array $config = [])
    {
        $payload = ['runId' => (string) $runId, 'nodeId' => (string) $nodeId, 'sequence' => (int) $sequence, 'first' => (int) $first];
        if ($tokenId !== null && $tokenId !== '') {
            $payload['tokenId'] = (string) $tokenId;
        }
        $retry = StepRetryPolicy::forJob($config);
        if ($retry['retry'] !== []) {
            $payload['retry'] = $retry['retry'];
        }
        $options = [
            'idempotencyKey' => $runId . ':' . $sequence,
            'runId' => (string) $runId,
            'concurrencyKey' => self::concurrencyKey($runId),
            'traceparent' => $traceparent === null || $traceparent === '' ? null : (string) $traceparent,
        ];
        if ($retry['maxAttempts'] !== null) {
            $options['maxAttempts'] = $retry['maxAttempts'];
        }
        $this->jobs->enqueue(new NewJob(
            $this->kinds->laneOf((string) $kind),
            WorkflowStepJob::KIND,
            $payload,
            $options
        ));
    }

    /**
     * The concurrency key the jobs of the run share.
     *
     * @param  string $runId
     * @return string
     */
    public static function concurrencyKey($runId)
    {
        return self::CONCURRENCY_PREFIX . $runId;
    }
}
