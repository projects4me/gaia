<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * One run of a workflow as its steps see it: the trigger payload, the
 * workflow, the user its changes are made as, and the records it changed
 * (so their events can start other workflows, see LoopGuard).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunContext
{
    /**
     * @var string
     */
    public $runId;

    /**
     * @var array {id, name, version}
     */
    public $workflow;

    /**
     * The user the workflow's changes to existing records are made as: the
     * workflow's owner, or whoever created it.
     *
     * @var string
     */
    public $actingUserId;

    /**
     * @var array The trigger payload.
     */
    public $payload;

    /**
     * The step being carried out: its run step id and node id. An actor
     * step records its wait under this id.
     *
     * @var array {id, nodeId}
     */
    public $step = ['id' => null, 'nodeId' => null];

    /**
     * @var array[] The 'Run agent' steps to tell the agents' runtimes about
     *              once the run is saved as waiting.
     */
    private $agentRequests = [];

    /**
     * Asks for the agent's runtime to be told about a step, once the run
     * waits for it (so a fast report can't arrive before the wait is saved).
     *
     * @param  array $step
     * @return void
     */
    public function requestAgent(array $step)
    {
        $this->agentRequests[] = $step;
    }

    /**
     * @var \Gaia\Libraries\Integrations\Execution\ExecuteRequest[] Connector calls to queue with the run's wait
     */
    private $connectorCalls = [];

    /**
     * Asks for a connector_action step's integration.execute call to be queued with the run's wait (ConnectorAction),
     * so its result cannot resume the step before the wait is saved.
     *
     * @param  \Gaia\Libraries\Integrations\Execution\ExecuteRequest $request
     * @return void
     */
    public function requestConnectorCall($request)
    {
        $this->connectorCalls[] = $request;
    }

    /**
     * @return \Gaia\Libraries\Integrations\Execution\ExecuteRequest[] The calls asked for, which are then forgotten
     */
    public function takeConnectorCalls()
    {
        $calls = $this->connectorCalls;
        $this->connectorCalls = [];

        return $calls;
    }

    /**
     * The versions the run's sub-processes call, fixed when it started (SubProcessPins).
     *
     * @var array workflowId => {id, number}
     */
    public $pins = [];

    /**
     * The Workflowversion the run is pinned to; null for a draft (a test or dry run of the draft). Transform
     * expressions are evaluated with its catalog version (TransformContext, WorkflowCatalogVersion).
     *
     * @var string|null
     */
    public $versionId = null;

    /**
     * The run's vars (Workflows D-019): the values its transform steps computed, run-wide, a later write of a name
     * winning. Steps read them as `vars`; the journal stores them on the run (Workflowrun.vars).
     *
     * @var array name => value
     */
    public $vars = [];

    /**
     * The run's record (Workflowrun entityType, entityId): the record its trigger event was about. Null for a run
     * without a stored row (a dry or test run), or whose row was read without them, which reads its trigger payload's
     * resource instead (record()).
     *
     * @var array|null {type, id}
     */
    public $entity = null;

    /**
     * @var array[] The runs sub-process steps called, launched once the run is saved as waiting.
     */
    private $calls = [];

    /**
     * Asks for a called run to be launched with the run's wait (SubProcessCall).
     *
     * @param  array $run As RunLauncher::launch takes it.
     * @return void
     */
    public function requestCall(array $run)
    {
        $this->calls[] = $run;
    }

    /**
     * @return array[] The requested calls, emptying the list.
     */
    public function takeCalls()
    {
        $calls = $this->calls;
        $this->calls = [];

        return $calls;
    }

    /**
     * @var array[] The waiting steps whose deadline timer is queued once the run is saved as waiting.
     */
    private $deadlines = [];

    /**
     * Asks for the finish-deadline timer of a waiting step (an 'Ask a user' step with a deadline) to be queued with
     * the run's wait.
     *
     * @param  array $step id, runId and finishBy.
     * @return void
     */
    public function requestDeadline(array $step)
    {
        $this->deadlines[] = $step;
    }

    /**
     * @return array[] The requested deadlines, emptying the list.
     */
    public function takeDeadlines()
    {
        $deadlines = $this->deadlines;
        $this->deadlines = [];

        return $deadlines;
    }

    /**
     * @return array[] The requested steps, emptying the list.
     */
    public function takeAgentRequests()
    {
        $requests = $this->agentRequests;
        $this->agentRequests = [];

        return $requests;
    }

    /**
     * @var array [model, event] pairs, one per record a step created or changed.
     */
    private $changes = [];

    /**
     * @param string $runId
     * @param array  $workflow     {id, name, version}
     * @param string $actingUserId
     * @param array  $payload
     */
    public function __construct($runId, array $workflow, $actingUserId, array $payload)
    {
        $this->runId = (string) $runId;
        $this->workflow = $workflow;
        $this->actingUserId = (string) $actingUserId;
        $this->payload = $payload;
    }

    /**
     * The context of a stored run: its id and version from the run row, its
     * name and acting user from the workflow (none when the workflow is gone).
     *
     * @param  array      $run      The workflow_runs row: id, workflowId, workflowVersion, pins, and optionally
     *                              actingUserId, entityType and entityId.
     * @param  array|null $workflow The workflow as WorkflowGraphReader::workflow returns it.
     * @param  array      $payload  What the run's steps read.
     * @return self
     */
    public static function forRun(array $run, $workflow, array $payload)
    {
        $context = new self(
            $run['id'],
            [
                'id' => $run['workflowId'],
                'name' => $workflow === null ? null : $workflow['name'],
                'version' => (int) $run['workflowVersion'],
                // A connector action runs only in an integration flow, on its workspace's connections (Workflows D-015).
                'kind' => $workflow === null ? null : ($workflow['kind'] ?? null),
                'workspaceId' => $workflow === null ? null : ($workflow['workspaceId'] ?? null),
            ],
            self::actingUserOf($run, $workflow),
            $payload
        );
        $context->pins = SubProcessPins::decode($run['pins'] ?? null);
        $versionId = (string) ($run['workflowVersionId'] ?? '');
        $context->versionId = $versionId === '' ? null : $versionId;
        $vars = json_decode((string) ($run['vars'] ?? ''), true);
        $context->vars = is_array($vars) ? $vars : [];
        if (array_key_exists('entityType', $run) || array_key_exists('entityId', $run)) {
            $context->entity = ['type' => $run['entityType'] ?? null, 'id' => $run['entityId'] ?? null];
        }

        return $context;
    }

    /**
     * The record the run is about: its row's entityType and entityId, or for a run without a row the trigger
     * payload's resource, as WorkflowRunner journals it.
     *
     * @return array|null {type, id}, both non-blank strings; null when the run has no record
     */
    public function record()
    {
        if ($this->entity !== null) {
            $type = $this->entity['type'] ?? null;
            $id = $this->entity['id'] ?? null;
        } else {
            $resource = isset($this->payload['resource']) && is_array($this->payload['resource']) ? $this->payload['resource'] : [];
            $type = $resource['type'] ?? null;
            $id = $resource['id'] ?? null;
        }
        if (!is_string($type) || !is_string($id) || $type === '' || $id === '') {
            return null;
        }

        return ['type' => $type, 'id' => $id];
    }

    /**
     * Who a stored run's steps act as: the run's own acting user when it has one (the connection's service user of a
     * run an inbound webhook started, Workflows D-016), else the workflow's owner or creator; none when the workflow
     * is gone.
     *
     * @param  array      $run
     * @param  array|null $workflow
     * @return string
     */
    private static function actingUserOf(array $run, $workflow)
    {
        if ($workflow === null) {
            return '';
        }
        $own = isset($run['actingUserId']) ? (string) $run['actingUserId'] : '';

        return $own !== '' ? $own : ($workflow['ownerId'] ?: $workflow['createdUser']);
    }

    /**
     * The values expressions read: the payload plus `workflow`, `run` and the run's `vars` (which win over a payload
     * key of that name). After an actor step the payload also holds `step`: what its actor answered (see
     * WaitingStepResumer).
     *
     * @return array
     */
    public function values()
    {
        return ['vars' => $this->vars] + $this->payload + ['workflow' => $this->workflow, 'run' => ['id' => $this->runId]];
    }

    /**
     * Merges values a transform step computed into the run's vars: a name set before is overwritten.
     *
     * @param  array $values name => value
     * @return void
     */
    public function setVars(array $values)
    {
        $this->vars = $values + $this->vars;
    }

    /**
     * The project the run is for.
     *
     * @return string|null
     */
    public function projectId()
    {
        return empty($this->payload['projectId']) ? null : (string) $this->payload['projectId'];
    }

    /**
     * The record the event is about, as `[model name, id]`, or null.
     *
     * @return array|null
     */
    public function subject()
    {
        $resource = isset($this->payload['resource']) ? $this->payload['resource'] : null;
        if (!is_array($resource) || empty($resource['type']) || empty($resource['id'])) {
            return null;
        }

        return [ucfirst((string) $resource['type']), (string) $resource['id']];
    }

    /**
     * Remember a record a step created or changed.
     *
     * @param  \Phalcon\Mvc\ModelInterface $record
     * @param  string                      $on TriggerEventCatalog::ON_CREATE or ON_UPDATE.
     * @return void
     */
    public function changed($record, $on)
    {
        $this->changes[] = [$record, $on];
    }

    /**
     * The records changed since the last call.
     *
     * @return array [model, event] pairs
     */
    public function takeChanges()
    {
        $changes = $this->changes;
        $this->changes = [];

        return $changes;
    }
}
