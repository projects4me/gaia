<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Workflows\AclRecordWriteGuard;
use Gaia\Libraries\Workflows\ActorStepRefusal;
use Gaia\Libraries\Workflows\ActorStepReports;
use Gaia\Libraries\Workflows\ActorSteps;
use Gaia\Libraries\Workflows\ProjectMembers;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use Gaia\Libraries\Workflows\UserReplies;
use Gaia\Libraries\Workflows\UserTaskCompletion;
use Gaia\Libraries\Workflows\WorkflowRecords;

/**
 * Workflowactorstep Controller
 *
 * The workflow steps waiting for an actor. An agent's runtime reads its
 * step (GET), claims it (PATCH `status: claimed`) and reports its outcome
 * (PATCH `outcome`, `comment`); a user completes a user task (PATCH
 * `outcome: done`, `values`: the form's record fields); the workflow then
 * goes on (ActorStepReports). All are fields on the standard PATCH (docs/dev/bundles.md C), not
 * routes of their own; the domain checks the state change, so the update
 * does not go through the generic model save.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowactorstepController extends RestController
{
    /**
     * Claims the step or reports its outcome, then returns the step.
     *
     * @return \Phalcon\Http\Response
     */
    public function patchAction()
    {
        global $currentUser;

        $update = $this->extractRequestAttributes();
        if (empty($update['id']) && !empty($this->id)) {
            $update['id'] = $this->id;
        }
        if (empty($update['id'])) {
            return $this->refuse(new ActorStepRefusal('The step id is required.', 422));
        }
        $this->id = (string) $update['id'];
        $update = $this->authorizeRecordUpdate($update);

        try {
            $this->reports()->update($this->id, $currentUser->id, $update);
        } catch (ActorStepRefusal $refusal) {
            return $this->refuse($refusal);
        }

        return $this->getAction();
    }

    /**
     * @return ActorStepReports
     */
    protected function reports()
    {
        $steps = new ActorSteps();
        $resumer = new QueuedStepResumer();
        $tasks = new UserTaskCompletion(
            new UserReplies($steps, $resumer),
            new WorkflowRecords(),
            new ProjectMembers(),
            new AclRecordWriteGuard($this->getDI()->has('acl') ? $this->getDI()->get('acl') : null)
        );

        return new ActorStepReports($steps, $resumer, $tasks);
    }

    /**
     * @param  ActorStepRefusal $refusal
     * @return \Phalcon\Http\Response
     */
    private function refuse(ActorStepRefusal $refusal)
    {
        $this->response->setStatusCode($refusal->getCode());
        $this->response->setJsonContent(['status' => 'ERROR', 'messages' => [$refusal->getMessage()]]);

        return $this->response;
    }
}
