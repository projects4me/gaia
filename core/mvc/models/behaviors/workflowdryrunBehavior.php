<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Workflows\DryRunRefusal;
use Gaia\Libraries\Workflows\DryRunRequest;
use Gaia\Libraries\Workflows\DryRunSample;
use Gaia\Libraries\Workflows\DryRunStatus;
use Gaia\Libraries\Workflows\TestRunPayload;
use Gaia\MVC\REST\Controllers\Components\Events\Support\LiveRecordEventEnvelopes;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a dry run as it is created (Workflows D-014): only `workflowId`, `source`, `sample` and
 * `outcomes` are taken from the request. DryRunRequest checks them and builds the trigger payload with the fields the
 * caller may read; the caller must be able to see the sample's project (403 otherwise). The row is stored `queued`
 * with that payload, for the job to run. A dry run is never changed by a request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class workflowdryrunBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if (method_exists($this, $eventType)) {
            return $this->$eventType($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     * @throws \Gaia\Exception\Access When the sample is outside the caller's projects.
     */
    protected function beforeValidationOnCreate($model)
    {
        $workflowId = is_scalar($model->workflowId ?? null) ? trim((string) $model->workflowId) : '';
        try {
            $prepared = $this->request()->prepare(
                $workflowId,
                $model->source ?? null,
                $model->sample ?? null,
                $model->outcomes ?? null
            );
        } catch (DryRunRefusal $refusal) {
            return $this->reject($model, $this->fieldOf($refusal), $refusal->getMessage());
        }
        $acl = $this->acl();
        if ($acl !== null) {
            $acl->assertProjectIdInScope((string) $prepared['projectId']);
        }

        $model->workflowId = $workflowId;
        $model->source = trim((string) $model->source);
        $model->sample = $prepared['sample'];
        $model->outcomes = $prepared['outcomes'];
        $model->payload = $prepared['payload'];
        $model->status = DryRunStatus::QUEUED;
        $model->result = null;
        $model->error = null;
        $model->deleted = 0;

        return true;
    }

    /**
     * A dry run is never changed by a request.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'A workflow dry run cannot be changed.');
    }

    /**
     * @return DryRunRequest
     */
    protected function request(): DryRunRequest
    {
        return new DryRunRequest(new DryRunSample(new TestRunPayload(new LiveRecordEventEnvelopes(), $this->acl())));
    }

    /**
     * The request's ACL, or null when authorization is off.
     *
     * @return \Gaia\Libraries\Security\Acl|null
     */
    protected function acl()
    {
        $di = \Phalcon\Di\Di::getDefault();

        return $di->has('acl') ? $di->get('acl') : null;
    }

    /**
     * The field a refusal is about.
     *
     * @param  DryRunRefusal $refusal
     * @return string
     */
    private function fieldOf(DryRunRefusal $refusal): string
    {
        $message = $refusal->getMessage();
        foreach (['source', 'sample', 'outcomes'] as $field) {
            if (strpos($message, $field) === 0) {
                return $field;
            }
        }

        return 'workflowId';
    }

    /**
     * Add a validation message and cancel the save.
     *
     * @param  ModelInterface $model
     * @param  string         $field
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $field, $message)
    {
        $model->appendMessage(new Message($message, $field, 'InvalidValue'));
        return false;
    }
}
