<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\MVC\Models\Workflowrun;
use Gaia\MVC\Models\Workflowrunstep;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Writes the run history: one workflow_runs row per run and one
 * workflow_run_steps row per step it took. Inputs and outputs are stored
 * as JSON text. A run whose actor step waits is left waiting, and is taken
 * on again once the step has an answer.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunJournal
{
    /**
     * @var SubProcessReturn|null Built on first use.
     */
    private $returns;

    /**
     * @param SubProcessReturn|null $returns Hands a called run's end back to its caller; the default when null.
     */
    public function __construct(?SubProcessReturn $returns = null)
    {
        $this->returns = $returns;
    }

    /**
     * Records a run as running.
     *
     * @param  array $run workflowId, workflowVersion, workflowVersionId, triggerNodeId, eventName, eventId,
     *                    entityType, entityId, projectId, parentRunId, depth, inputs, pins (optional),
     *                    traceparent (optional)
     * @return string The run id.
     */
    public function start(array $run)
    {
        $row = new Workflowrun();
        $row->id = create_guid();
        $row->workflowId = (string) $run['workflowId'];
        $row->workflowVersion = (int) $run['workflowVersion'];
        $row->workflowVersionId = (string) $run['workflowVersionId'];
        $row->triggerNodeId = (string) $run['triggerNodeId'];
        $row->eventName = self::textOrNull($run['eventName']);
        $row->eventId = self::textOrNull($run['eventId']);
        $row->entityType = self::textOrNull(isset($run['entityType']) ? $run['entityType'] : null);
        $row->entityId = self::textOrNull(isset($run['entityId']) ? $run['entityId'] : null);
        $row->projectId = self::textOrNull($run['projectId']);
        $row->parentRunId = self::textOrNull($run['parentRunId']);
        // A run no other run caused starts its own chain.
        $row->chain = self::textOrNull(isset($run['chain']) ? $run['chain'] : null) ?? $row->id;
        $row->depth = (int) $run['depth'];
        $row->status = RunStatus::RUNNING;
        $row->inputs = json_encode($run['inputs']);
        $row->pins = empty($run['pins']) ? null : json_encode($run['pins']);
        $row->traceparent = RunTrace::normalize(isset($run['traceparent']) ? $run['traceparent'] : null);
        $row->startedAt = self::now();
        $this->save($row);

        return (string) $row->id;
    }

    /**
     * Records a step, and when the step carries the run's vars (a transform step, Workflows D-019) stores them on the
     * run.
     *
     * @param  string $runId
     * @param  array  $step id (optional), tokenId (optional), sequence, nodeId, category, kind, status, port, inputs, outputs, error, startedAt, finishedAt, durationMs, dbWrites (optional), vars (optional)
     * @return void
     */
    public function step($runId, array $step)
    {
        $row = new Workflowrunstep();
        $row->id = empty($step['id']) ? create_guid() : (string) $step['id'];
        $row->runId = (string) $runId;
        $row->tokenId = self::textOrNull($step['tokenId'] ?? null);
        $row->sequence = (int) $step['sequence'];
        $row->nodeId = (string) $step['nodeId'];
        $row->category = (string) $step['category'];
        $row->kind = (string) $step['kind'];
        $row->status = (string) $step['status'];
        $row->port = self::textOrNull($step['port']);
        $row->inputs = json_encode($step['inputs']);
        $row->outputs = json_encode($step['outputs']);
        $row->error = self::textOrNull($step['error']);
        $row->startedAt = $step['startedAt'];
        $row->finishedAt = $step['finishedAt'];
        $row->durationMs = (int) $step['durationMs'];
        $row->dbWrites = isset($step['dbWrites']) ? (int) $step['dbWrites'] : null;
        $row->payloadBytes = self::payloadBytes($row->inputs, $row->outputs);
        $this->save($row);
        if (isset($step['vars']) && is_array($step['vars'])) {
            $run = $this->runRow($runId);
            if ($run) {
                $run->vars = json_encode($step['vars'], JSON_THROW_ON_ERROR);
                $this->save($run);
            }
        }
    }

    /**
     * Records how a run ended, or that it waits for an actor, or (one of its tokens ended while another is active)
     * that it is still running, or that it compensates (RunCompensation). A run a sub-process called that completes
     * or fails resumes its caller's waiting step (SubProcessReturn), in the same transaction.
     *
     * @param  string      $runId
     * @param  string      $status RunStatus::COMPLETED, FAILED, WAITING, RUNNING or COMPENSATING.
     * @param  string|null $error
     * @return void
     */
    public function finish($runId, $status, $error = null)
    {
        $row = $this->runRow($runId);
        if (!$row) {
            return;
        }
        $row->status = (string) $status;
        $row->error = self::textOrNull($error);
        $live = [RunStatus::WAITING, RunStatus::RUNNING, RunStatus::COMPENSATING];
        $row->finishedAt = in_array($status, $live, true) ? null : self::now();
        $this->save($row);
        if ($status === RunStatus::COMPLETED || $status === RunStatus::FAILED) {
            $this->returns()->ended($row->toArray(), $status === RunStatus::COMPLETED, $error, $this);
        }
    }

    /**
     * @return SubProcessReturn
     */
    private function returns()
    {
        if ($this->returns === null) {
            $this->returns = new SubProcessReturn();
        }

        return $this->returns;
    }

    /**
     * A waiting step and its run, both as stored; null when the step is not
     * waiting (any more) or its run is not live (running or waiting: a run
     * waits only once every token waits).
     *
     * @param  string $stepId
     * @return array|null {step, run}
     */
    public function waitingStep($stepId)
    {
        $step = Workflowrunstep::findFirst([
            'conditions' => 'id = :id: AND status = :status: AND deleted = false',
            'bind' => ['id' => (string) $stepId, 'status' => RunStatus::WAITING],
        ]);
        $run = $step ? $this->runRow($step->runId) : null;
        if (!$run || ($run->status !== RunStatus::WAITING && $run->status !== RunStatus::RUNNING)) {
            return null;
        }

        return ['step' => $step->toArray(), 'run' => $run->toArray()];
    }

    /**
     * Records the answer to a waiting step and sets its run running again.
     * The step moves on only while it still waits, in one conditional
     * UPDATE, so two answers racing for it can't both carry the run on.
     *
     * @param  string $stepId
     * @param  string $port    The port the run goes on by.
     * @param  array  $outputs Added to what the step recorded when it started.
     * @param  int|null $externalMs The time its connector call took, for a connector step (Workflows D-013).
     * @return bool False when the step no longer waits.
     */
    public function answer($stepId, $port, array $outputs, $externalMs = null)
    {
        $step = Workflowrunstep::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => (string) $stepId]]);
        if (!$step) {
            return false;
        }
        $started = json_decode((string) $step->outputs, true);

        return $this->settle($step, RunStatus::COMPLETED, $port, (is_array($started) ? $started : []) + $outputs, null, $externalMs);
    }

    /**
     * Records that a waiting step failed once it was resumed (a connector action's dead call, Workflows D-015) and
     * sets its run running again, as answer() does. The step is journaled as a failing step is (Workflows D-008): its
     * class and message as outputs, so the step after its error port reads them as `error`, and the port it goes on
     * by, or none when no error port catches it.
     *
     * @param  string      $stepId
     * @param  string|null $port    The error port the run goes on by; null when the failure fails the run.
     * @param  string      $class   The failure's class (ErrorPorts).
     * @param  string      $message
     * @param  int|null    $externalMs The time its connector call took, when known (Workflows D-013).
     * @return bool False when the step no longer waits.
     */
    public function failWaiting($stepId, $port, $class, $message, $externalMs = null)
    {
        $step = Workflowrunstep::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => (string) $stepId]]);
        if (!$step) {
            return false;
        }

        return $this->settle(
            $step,
            RunStatus::FAILED,
            $port,
            ['class' => (string) $class, 'message' => (string) $message],
            (string) $message,
            $externalMs
        );
    }

    /**
     * Ends a waiting step and sets its run running, while the step still waits.
     *
     * @param  Workflowrunstep $step
     * @param  string          $status
     * @param  string|null     $port
     * @param  array           $outputs
     * @param  string|null     $error
     * @param  int|null        $externalMs
     * @return bool False when the step no longer waits.
     */
    private function settle($step, $status, $port, array $outputs, $error, $externalMs = null)
    {
        $stepId = (string) $step->id;
        $encoded = json_encode($outputs);
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        // The step and its run change together, or a failed run write would
        // leave a completed step that no retry finds.
        $db->begin();
        try {
            $db->execute(
                'UPDATE workflow_run_steps SET "status" = ?, "port" = ?, "outputs" = ?, "error" = ?, "finishedAt" = ?,'
                . ' "durationMs" = ?, "externalMs" = ?, "payloadBytes" = ?, "dateModified" = ?'
                . ' WHERE id = ? AND "status" = ?',
                [
                    $status,
                    $port === null || $port === '' ? null : (string) $port,
                    $encoded,
                    $error,
                    self::now(),
                    max(0, (time() - strtotime($step->startedAt . ' UTC')) * 1000),
                    $externalMs === null ? null : max(0, (int) $externalMs),
                    self::payloadBytes($step->inputs, $encoded),
                    self::now(),
                    (string) $stepId,
                    RunStatus::WAITING,
                ]
            );
            if ($db->affectedRows() !== 1) {
                $db->rollback();

                return false;
            }

            $run = $this->runRow($step->runId);
            if ($run) {
                $run->status = RunStatus::RUNNING;
                $this->save($run);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return true;
    }

    /**
     * The step a run took at a sequence, as stored; null when it has not
     * taken one. The step key is (runId, sequence), unique in workflow_run_steps.
     *
     * @param  string $runId
     * @param  int    $sequence
     * @return array|null
     */
    public function stepAt($runId, $sequence)
    {
        $step = Workflowrunstep::findFirst([
            'conditions' => 'runId = :runId: AND sequence = :sequence:',
            'bind' => ['runId' => (string) $runId, 'sequence' => (int) $sequence],
        ]);

        return $step ? $step->toArray() : null;
    }

    /**
     * Whether the run took a completed step at the node: a join that went on.
     *
     * @param  string $runId
     * @param  string $nodeId
     * @return bool
     */
    public function tookStepAt($runId, $nodeId)
    {
        return Workflowrunstep::count([
            'conditions' => 'runId = :runId: AND nodeId = :nodeId: AND status = :status: AND deleted = false',
            'bind' => ['runId' => (string) $runId, 'nodeId' => (string) $nodeId, 'status' => RunStatus::COMPLETED],
        ]) > 0;
    }

    /**
     * What the last answered actor or sub-process step before a sequence answered, of the
     * token's branch when a token is given: the `step` values the steps after
     * it read. Null when no such step was answered.
     *
     * @param  string      $runId
     * @param  int         $before
     * @param  string|null $tokenId
     * @return array|null
     */
    public function lastAnswer($runId, $before, $tokenId = null)
    {
        $step = $this->lastStep(
            $runId,
            $before,
            $tokenId,
            // A sub-process answers with its called run's outputs (SubProcessReturn).
            // A loop answers with its child runs' outputs (LoopProgress).
            // A connector action answers with its operation's output (ConnectorStepResumer).
            '(category = :category: OR (category = :flow: AND (kind = :call: OR kind = :loop:))'
            . ' OR (category = :action: AND kind = :connector:)) AND status = :status:',
            [
                'category' => NodeKindCatalog::ACTOR,
                'action' => NodeKindCatalog::ACTION,
                'connector' => ConnectorAction::KIND,
                'flow' => NodeKindCatalog::FLOW,
                'call' => NodeKindCatalog::SUB_PROCESS,
                'loop' => NodeKindCatalog::LOOP_OVER,
                'status' => RunStatus::COMPLETED,
            ]
        );

        return $step === null ? null : self::outputsOf($step);
    }

    /**
     * The error of the step directly before a sequence, of the token's branch when a token is given, when that step
     * failed: the `error` values (class, message) the step after an error port reads (Workflows D-008). Null when the
     * step before did not fail, so a failure handled earlier on the branch is not read again. A run whose step failed
     * without an error port ends there, so a failed step before a live step was routed.
     *
     * @param  string      $runId
     * @param  int         $before
     * @param  string|null $tokenId
     * @return array|null
     */
    public function lastError($runId, $before, $tokenId = null)
    {
        $step = $this->lastStep($runId, $before, $tokenId);

        return $step !== null && $step->status === RunStatus::FAILED ? self::outputsOf($step) : null;
    }

    /**
     * The run's last step before a sequence that meets the conditions, of the token's branch when a token is given;
     * null when there is none.
     *
     * @param  string      $runId
     * @param  int         $before
     * @param  string|null $tokenId
     * @param  string|null $conditions PHQL over Workflowrunstep, with bound parameters; null for any step
     * @param  array       $bind       The conditions' parameters
     * @return Workflowrunstep|null
     */
    private function lastStep($runId, $before, $tokenId, $conditions = null, array $bind = [])
    {
        $where = 'runId = :runId: AND sequence < :before: AND deleted = false';
        if ($conditions !== null) {
            $where .= ' AND ' . $conditions;
        }
        $bind += ['runId' => (string) $runId, 'before' => (int) $before];
        if ($tokenId !== null && $tokenId !== '') {
            $where .= ' AND tokenId = :tokenId:';
            $bind['tokenId'] = (string) $tokenId;
        }
        $step = Workflowrunstep::findFirst([
            'conditions' => $where,
            'bind' => $bind,
            'order' => 'sequence DESC',
        ]);

        return $step ?: null;
    }

    /**
     * A journal step's outputs, decoded; an empty array when they are not an object.
     *
     * @param  Workflowrunstep $step
     * @return array
     */
    private static function outputsOf($step)
    {
        $outputs = json_decode((string) $step->outputs, true);

        return is_array($outputs) ? $outputs : [];
    }

    /**
     * The highest step sequence a run has used.
     *
     * @param  string $runId
     * @return int
     */
    public function lastSequence($runId)
    {
        return (int) Workflowrunstep::maximum([
            'column' => 'sequence',
            'conditions' => 'runId = :runId:',
            'bind' => ['runId' => (string) $runId],
        ]);
    }

    /**
     * The current time as stored in datetime columns.
     *
     * @return string
     */
    public static function now()
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * @param  string $runId
     * @return Workflowrun|false
     */
    private function runRow($runId)
    {
        return Workflowrun::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => (string) $runId]]);
    }

    /**
     * @param  \Phalcon\Mvc\ModelInterface $row
     * @return void
     * @throws \RuntimeException When the row does not save.
     */
    private function save($row)
    {
        if (!$row->save()) {
            $messages = array_map(function ($message) {
                return $message->getMessage();
            }, $row->getMessages());
            throw new \RuntimeException('Could not write the workflow run history: ' . implode(' ', $messages));
        }
    }

    /**
     * The size of a step's inputs and outputs JSON in bytes (Workflows D-013).
     *
     * @param  string|null $inputs
     * @param  string|null $outputs
     * @return int
     */
    private static function payloadBytes($inputs, $outputs)
    {
        return strlen((string) $inputs) + strlen((string) $outputs);
    }

    /**
     * @param  mixed $value
     * @return string|null
     */
    private static function textOrNull($value)
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
