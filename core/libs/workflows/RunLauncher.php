<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Launches a run inside the caller's transaction: records it once (EventRuns), with the versions its sub-processes
 * call (SubProcessPins), opens its first token at the trigger node (RunTokens) and queues the trigger node as its
 * first workflow.step job, on the lane of the trigger kind's side-effect class (Runtime D-005). Runs an event starts
 * (EventRunStarter) and runs a sub-process step calls (WorkflowStepJob) both start here.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunLauncher
{
    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var EventRuns
     */
    private $runs;

    /**
     * @var RunTokens
     */
    private $tokens;

    /**
     * @var NodeKindCatalog
     */
    private $kinds;

    /**
     * @var SubProcessPins
     */
    private $pins;

    /**
     * @param AdapterInterface    $db   The connection of the caller's transaction.
     * @param JobQueue            $jobs Queues on the same connection.
     * @param SubProcessPins|null $pins
     */
    public function __construct(AdapterInterface $db, JobQueue $jobs, ?SubProcessPins $pins = null)
    {
        $this->jobs = $jobs;
        $this->runs = new EventRuns($db);
        $this->tokens = new RunTokens($db);
        $this->kinds = new NodeKindCatalog();
        $this->pins = $pins ?: new SubProcessPins();
    }

    /**
     * Launches the run unless its event already started it.
     *
     * @param  array       $run         As EventRuns::start takes it, without pins.
     * @param  string      $triggerKind The kind of the trigger node the run starts at.
     * @param  string|null $traceparent
     * @return string|null The new run's id; null when the event already started this workflow at this trigger.
     */
    public function launch(array $run, $triggerKind, $traceparent = null)
    {
        $run['pins'] = $this->pins->of($run['workflowVersionId']);
        $traceparent = RunTrace::normalize($traceparent);
        $run['traceparent'] = $traceparent;
        $runId = $this->runs->start($run);
        if ($runId === null) {
            return null;
        }
        $tokenId = $this->tokens->open($runId, $run['triggerNodeId']);
        $this->jobs->enqueue(new NewJob(
            $this->kinds->laneOf($triggerKind),
            EventRunStarter::STEP_KIND,
            ['runId' => $runId, 'tokenId' => $tokenId, 'nodeId' => (string) $run['triggerNodeId'], 'sequence' => 1],
            [
                'idempotencyKey' => $runId . ':1',
                'runId' => $runId,
                'concurrencyKey' => WorkflowStepQueue::concurrencyKey($runId),
                'traceparent' => $traceparent !== null && $traceparent !== '' ? (string) $traceparent : null,
            ]
        ));

        return $runId;
    }

    /**
     * Launches the run a sub-process step calls, or finds the one an earlier attempt of the same step launched (its
     * event id is the step's id), so the step never waits on no run.
     *
     * @param  array       $run         As EventRuns::start takes it, without pins.
     * @param  string|null $traceparent
     * @return string The called run's id.
     */
    public function call(array $run, $traceparent = null)
    {
        $runId = $this->launch($run, NodeKindCatalog::CALLED, $traceparent);

        return $runId ?? (string) $this->runs->startedBy($run['workflowId'], $run['eventId'], $run['triggerNodeId']);
    }
}
