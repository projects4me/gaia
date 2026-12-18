<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\RunCancellation;
use Gaia\Libraries\Workflows\RunReplay;
use Gaia\Libraries\Workflows\RunReplayRefusal;
use Gaia\Libraries\Workflows\RunRetry;
use Gaia\Libraries\Workflows\RunRetryRefusal;
use Gaia\Libraries\Workflows\RunStatus;
use Gaia\Libraries\Workflows\TestRunPayload;
use Gaia\Libraries\Workflows\TestRunRefusal;
use Gaia\Libraries\Workflows\WorkflowTestRun;
use Gaia\MVC\REST\Controllers\Common\StatusOnlyPatch;
use Gaia\MVC\REST\Controllers\Components\Events\Support\LiveRecordEventEnvelopes;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Workflowrun Controller
 *
 * The run history is read with the standard GET (list, filter by `workflowId`
 * or `entityType` and `entityId`, include `steps`); the engine writes it, so
 * there is no PUT or DELETE. A PATCH only moves a run's status: `status:
 * cancelled` on a running or waiting run (RunCancellation, Runtime D-008)
 * also cancels its waiting steps and its jobs, and a run that already ended
 * is a 409; `status: running` retries a failed run from its failed step
 * (RunRetry), and any other run is a 422; any other change is a 400. A POST
 * with `replayOfRunId` replays that ended run with the same input (RunReplay,
 * Workflows D-020): a new run linked to it by `replayOfRunId`, on the
 * workflow's current published version, and the response is the new run. It
 * needs the run's update permission and project scope, as a retry does; an
 * unknown run is a 404, and a run that is still open or was called by a
 * sub-process, a workflow that is not Active or not published, a trigger
 * that is gone or changed, a project out of the workflow's scope or a used
 * budget is a 422 with the reason. A POST with `test: true` is a test run:
 * the workflow runs against the chosen `entityId` with its actions simulated
 * (nothing is written, no agent runs) and the response is the run, with the
 * path taken and each step's resolved inputs, without saving it. A POST
 * with neither `test` nor `replayOfRunId` is refused. For a test run the user
 * must be able to read the workflow, its nodes and its edges; the record's
 * project must be one the user can read and
 * in the workflow's scope; the record's fields the user may not read
 * are left out of the run.
 *
 * Attributes of a test run: `workflowId`, `entityId` (the record the trigger
 * is about), optional `entityType`, `triggerNodeId` (when the workflow has
 * several triggers), `changes` (field => {before, after}, for update triggers),
 * `actorPorts` (actor node id => the port its simulated step takes) and
 * `projectId` (for a schedule trigger).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowrunController extends RestController
{
    use StatusOnlyPatch;

    /**
     * Cancel the run, then answer with it.
     *
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\BadRequest
     * @throws \Gaia\Exception\Conflict
     * @throws \Gaia\Exception\ResourceNotFound
     */
    public function patchAction()
    {
        $attributes = $this->authorizeRecordUpdate($this->statusPatch());
        if (!in_array($attributes['status'], [RunStatus::CANCELLED, RunStatus::RUNNING], true)) {
            throw new \Gaia\Exception\BadRequest(
                "A run's status can only be set to '" . RunStatus::CANCELLED . "' or '" . RunStatus::RUNNING . "'."
            );
        }
        if (!\Gaia\MVC\Models\Workflowrun::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $this->id],
        ])) {
            throw new \Gaia\Exception\ResourceNotFound('The run was not found.');
        }

        $db = $this->getDI()->getShared('db');
        if ($attributes['status'] === RunStatus::RUNNING) {
            try {
                (new RunRetry($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings())))->retry($this->id);
            } catch (RunRetryRefusal $refusal) {
                return $this->refuse($refusal);
            }

            return $this->getAction();
        }
        $cancellation = new RunCancellation($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        if (!$cancellation->cancel($this->id)) {
            throw new \Gaia\Exception\Conflict('Only a running or waiting run can be cancelled.');
        }

        return $this->getAction();
    }

    /**
     * Replays a run (`replayOfRunId`), or simulates a run of the workflow (`test`) and returns it.
     *
     * @return \Phalcon\Http\Response
     */
    public function postAction()
    {
        $attributes = $this->extractRequestAttributes();
        if (array_key_exists('replayOfRunId', $attributes)) {
            $replayOf = $attributes['replayOfRunId'];
            if (!is_string($replayOf) || trim($replayOf) === '' || trim($replayOf) !== $replayOf) {
                return $this->refuse(new RunReplayRefusal('replayOfRunId must be the id of a run.', 422));
            }
            if (!empty($attributes['test'])) {
                return $this->refuse(
                    new RunReplayRefusal('A replay cannot be a test run; send one of replayOfRunId or test.', 422)
                );
            }

            return $this->replay($replayOf);
        }
        if (empty($attributes['test'])) {
            return $this->refuse(
                new TestRunRefusal(
                    'Runs are written by the workflow engine; send test: true to test run a workflow'
                    . ' or replayOfRunId to replay a run.',
                    422
                )
            );
        }
        if (empty($attributes['workflowId'])) {
            return $this->refuse(new TestRunRefusal('workflowId is required.', 422));
        }

        $this->assertWorkflowReadable();

        $workflowId = (string) $attributes['workflowId'];
        $changes = $this->arrayAttribute($attributes, 'changes');
        $actorPorts = $this->arrayAttribute($attributes, 'actorPorts');

        try {
            $run = new WorkflowTestRun();
            $trigger = $run->trigger($workflowId, $this->attribute($attributes, 'triggerNodeId'));
            $payload = (new TestRunPayload(new LiveRecordEventEnvelopes(), $this->acl()))->build(
                $trigger,
                $this->attribute($attributes, 'entityType'),
                $this->attribute($attributes, 'entityId'),
                $changes,
                $this->attribute($attributes, 'projectId')
            );
            $this->assertProjectReadable(isset($payload['projectId']) ? $payload['projectId'] : null);
            $result = $run->run($workflowId, $trigger['id'], $payload, $actorPorts);
        } catch (TestRunRefusal $refusal) {
            return $this->refuse($refusal);
        }

        return $this->returnResponse(array(
            'data' => array(
                'type' => 'workflowrun',
                'id' => create_guid(),
                'attributes' => array('test' => true) + $result,
            ),
        ));
    }

    /**
     * Replays the run and answers with the new run.
     *
     * @param  string $runId The run to replay
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\Access
     */
    private function replay($runId)
    {
        if ($this->acl() !== null) {
            $this->acl()->checkModelAccess('Workflowrun', 'update');
        }
        if (!\Gaia\MVC\Models\Workflowrun::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $runId],
        ])) {
            return $this->refuse(new RunReplayRefusal('The run was not found.', 404));
        }
        if ($this->acl() !== null) {
            $this->acl()->assertWriteInScope('Workflowrun', [], $runId);
        }

        $db = $this->getDI()->getShared('db');
        try {
            $this->id = (new RunReplay($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings())))->replay($runId);
        } catch (RunReplayRefusal $refusal) {
            return $this->refuse($refusal);
        }

        return $this->getAction();
    }

    /**
     * A test run shows the workflow's path and each node's resolved settings,
     * so the user must be able to read the workflow, its nodes (with their
     * settings) and its edges.
     *
     * @return void
     * @throws \Gaia\Exception\Access
     */
    private function assertWorkflowReadable()
    {
        if ($this->acl() === null) {
            return;
        }
        foreach (['Workflow', 'Workflownode', 'Workflowedge'] as $model) {
            $this->acl()->checkModelAccess($model, 'get');
        }
        if (!$this->acl()->isFieldActionAllowed('Workflownode', 'config', 'get')) {
            throw new \Gaia\Exception\Access('Access Denied');
        }
    }

    /**
     * A test run shows the record's fields, so the record's project must be
     * one the user can read. A run without a project (a record outside any
     * project, a schedule for none) is only for users who see every project.
     *
     * @param  string|null $projectId
     * @return void
     * @throws \Gaia\Exception\Access
     */
    private function assertProjectReadable($projectId)
    {
        if ($this->acl() !== null) {
            $this->acl()->assertProjectIdInScope((string) $projectId);
        }
    }

    /**
     * The request's ACL, or null when authorization is off.
     *
     * @return \Gaia\Libraries\Security\Acl|null
     */
    private function acl()
    {
        return $this->getDI()->has('acl') ? $this->getDI()->get('acl') : null;
    }

    /**
     * @param  array  $attributes
     * @param  string $name
     * @return string|null
     */
    private function attribute(array $attributes, $name)
    {
        return isset($attributes[$name]) && $attributes[$name] !== '' ? (string) $attributes[$name] : null;
    }

    /**
     * @param  array  $attributes
     * @param  string $name
     * @return array
     */
    private function arrayAttribute(array $attributes, $name)
    {
        return isset($attributes[$name]) && is_array($attributes[$name]) ? $attributes[$name] : [];
    }

    /**
     * @param  \RuntimeException $refusal A TestRunRefusal, a RunRetryRefusal or a RunReplayRefusal
     * @return \Phalcon\Http\Response
     */
    private function refuse(\RuntimeException $refusal)
    {
        $this->response->setStatusCode($refusal->getCode());
        $this->response->setJsonContent(['status' => 'ERROR', 'messages' => [$refusal->getMessage()]]);

        return $this->response;
    }
}
