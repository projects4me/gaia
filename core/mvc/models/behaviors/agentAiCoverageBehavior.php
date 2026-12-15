<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Agents\AgentAiCoverage;
use Gaia\Libraries\Agents\AiSettingValues;
use Gaia\Libraries\Agents\WorkspaceAiCoverage;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * An agent's AI-for-all-projects switch (Docs D-019). Turning it on or off
 * needs a workspace admin (403); an agent with it on must stay live,
 * delegable and the only one of its workspace with it on (422). After the
 * save, in its transaction, the workspace's projects' AI settings follow:
 * on covers them all, off and a delete withdraw the agent from them. The
 * rules are {@see AgentAiCoverage}'s, the rows {@see WorkspaceAiCoverage}'s.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class agentAiCoverageBehavior extends Behavior implements BehaviorInterface
{
    /**
     * What each model's save does to the switch, from its check to its
     * after-save: 'on', 'off' or null, keyed by spl_object_id.
     *
     * @var array
     */
    private $pending = [];

    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     * @throws \Gaia\Exception\Access When a caller who is not a workspace admin turns it on or off
     * @throws \RuntimeException      When the projects' AI settings could not follow (the save rolls back)
     */
    public function notify($eventType, ModelInterface $model)
    {
        switch ($eventType) {
            case 'beforeValidationOnCreate':
                return $this->check($model, null);
            case 'beforeValidationOnUpdate':
                if ($this->isDeleting($model)) {
                    return true;
                }
                return $this->check($model, $model->getSnapshotData());
            case 'afterCreate':
            case 'afterUpdate':
                $this->follow($model);
                return null;
        }
        return null;
    }

    /**
     * Normalize the value, authorize a change and validate the agent.
     *
     * @param  ModelInterface $model
     * @param  array|null     $snapshot
     * @return bool
     */
    protected function check($model, $snapshot)
    {
        $value = $model->readAttribute('aiAllProjects');
        $on = $this->normalize($model, $value);
        $changed = $this->rule()->isChange($snapshot, $value);
        $this->pending[spl_object_id($model)] = $changed ? ($on ? 'on' : 'off') : null;
        if ($changed) {
            $this->authorize();
        }
        if ($on && ($changed || $this->scopesChanged($model, $snapshot))) {
            return $this->validate($model);
        }
        return true;
    }

    /**
     * Store the switch as '1' or '0', whatever form it was sent in.
     *
     * @param  ModelInterface $model
     * @param  mixed          $value
     * @return bool Whether it is on
     */
    protected function normalize($model, $value)
    {
        $on = AiSettingValues::isOn($value);
        $model->writeAttribute('aiAllProjects', $on ? '1' : '0');
        return $on;
    }

    /**
     * @return void
     * @throws Access When the caller is not a workspace admin
     */
    protected function authorize()
    {
        if (!$this->callerIsWorkspaceAdmin()) {
            throw new Access(AgentAiCoverage::NOT_ADMIN);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool False, with the reason on aiAllProjects, when the agent may not have it on
     */
    protected function validate($model)
    {
        $error = $this->rule()->error($model);
        if ($error === null) {
            return true;
        }
        $model->appendMessage(new Message($error, 'aiAllProjects', 'InvalidValue'));
        return false;
    }

    /**
     * @param  ModelInterface $model
     * @param  array|null     $snapshot
     * @return bool
     */
    protected function scopesChanged($model, $snapshot)
    {
        return is_array($snapshot)
            && ($snapshot['delegationScopes'] ?? null) !== $model->readAttribute('delegationScopes');
    }

    /**
     * After the save, in its transaction: cover the workspace, withdraw the agent, or nothing.
     *
     * @param  ModelInterface $model
     * @return void
     */
    protected function follow($model)
    {
        $key = spl_object_id($model);
        $change = $this->pending[$key] ?? null;
        unset($this->pending[$key]);

        if ($this->isDeleting($model) || $change === 'off') {
            $this->coverage()->withdraw((string) $model->readAttribute('id'));
        } elseif ($change === 'on') {
            $this->coverage()->apply($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function isDeleting($model)
    {
        return isset($model->isDeleting) && $model->isDeleting;
    }

    /**
     * A workspace admin is whoever may update workspaces (Workspaces D-003).
     *
     * @return bool
     */
    protected function callerIsWorkspaceAdmin()
    {
        return WorkspaceAdmin::isCaller();
    }

    /**
     * @return AgentAiCoverage
     */
    protected function rule()
    {
        return new AgentAiCoverage();
    }

    /**
     * @return WorkspaceAiCoverage
     */
    protected function coverage()
    {
        return new WorkspaceAiCoverage();
    }
}
