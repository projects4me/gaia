<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Project;
use Gaia\MVC\Models\Projectai;
use Gaia\MVC\Models\User;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards a project's AI settings (Docs AI): the project exists and has no other row, projectId never
 * changes, the acting agent is live, delegable and in the project's workspace (required when enabled), and the
 * limits are non-negative (whole numbers for the request limits, decimals for the budgets; null means no limit).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class projectaiBehavior extends Behavior implements BehaviorInterface
{
    const PROVIDER_MAX = 50;
    const INT_MAX = 2147483647;
    const BUDGET_MAX = 1000000000;
    const LIVE_STATUSES = ['active', 'invited'];
    const INT_LIMITS = ['userRequestsPerHour', 'projectRequestsPerHour'];
    const DECIMAL_LIMITS = ['userBudgetUsd', 'projectBudgetUsd'];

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
     */
    protected function beforeValidationOnCreate($model)
    {
        $this->normalize($model);
        $project = $this->findProject($model);
        if (!$project) {
            return $this->reject($model, 'projectId', 'projectId must be an existing project.');
        }
        if ($this->findOtherForProject($model)) {
            return $this->reject($model, 'projectId', 'The project already has its AI settings.');
        }
        return $this->checkRules($model, $project, true);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $this->normalize($model);
        $snapshot = $model->getSnapshotData();
        if (is_array($snapshot) && ($snapshot['projectId'] ?? null) !== $model->projectId) {
            return $this->reject($model, 'projectId', 'projectId cannot be changed.');
        }
        $project = $this->findProject($model);
        if (!$project) {
            return $this->reject($model, 'projectId', 'projectId must be an existing project.');
        }
        return $this->checkRules($model, $project);
    }

    /**
     * @param  ModelInterface $model
     * @param  object         $project
     * @return bool
     */
    protected function checkRules($model, $project, $isCreate = false)
    {
        return $this->checkProvider($model)
            && $this->checkLimits($model)
            && $this->checkAgent($model, $project, $isCreate);
    }

    /**
     * Trim the text fields and turn blank ones into null, so every check and the stored row see the same value.
     *
     * @param  ModelInterface $model
     * @return void
     */
    protected function normalize($model)
    {
        foreach (['projectId', 'provider', 'agentId'] as $field) {
            $value = $model->$field ?? null;
            if (is_string($value)) {
                $value = trim($value);
                $model->$field = ($value === '' && $field !== 'projectId') ? null : $value;
            }
        }
        foreach (array_merge(self::INT_LIMITS, self::DECIMAL_LIMITS) as $field) {
            $value = $model->$field ?? null;
            if (is_string($value) && trim($value) === '') {
                $model->$field = null;
            }
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkProvider($model)
    {
        $provider = $model->provider ?? null;
        if ($provider !== null && (!is_string($provider) || mb_strlen($provider) > self::PROVIDER_MAX)) {
            return $this->reject($model, 'provider', 'provider must be at most ' . self::PROVIDER_MAX . ' characters.');
        }
        return true;
    }

    /**
     * Each limit is null (no limit) or a non-negative number; the request limits are whole numbers.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkLimits($model)
    {
        foreach (self::INT_LIMITS as $field) {
            $value = $model->$field ?? null;
            if ($value === null) {
                continue;
            }
            if (is_float($value) && floor($value) == $value) {
                $value = (int) $value;
            }
            $valid = is_int($value)
                ? ($value >= 0 && $value <= self::INT_MAX)
                : (is_string($value) && ctype_digit(trim($value)) && strlen(trim($value)) <= 10 && (int) $value <= self::INT_MAX);
            if (!$valid) {
                return $this->reject($model, $field, $field . ' must be a whole number of 0 or more, or empty for no limit.');
            }
            $model->$field = (int) $value;
        }
        foreach (self::DECIMAL_LIMITS as $field) {
            $value = $model->$field ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value > self::BUDGET_MAX) {
                return $this->reject($model, $field, $field . ' must be a number of 0 or more, or empty for no limit.');
            }
            $model->$field = (float) $value;
        }
        return true;
    }

    /**
     * The acting agent is required when AI is enabled. When given, it must be live, delegable and in the project's
     * workspace.
     *
     * @param  ModelInterface $model
     * @param  object         $project
     * @return bool
     */
    protected function checkAgent($model, $project, $isCreate = false)
    {
        $agentId = $model->agentId ?? null;
        if ($agentId !== null && !is_string($agentId)) {
            return $this->reject($model, 'agentId', 'agentId must be a string.');
        }
        $enabled = self::isOn($model->enabled ?? null);
        if ($agentId === null) {
            if ($enabled) {
                return $this->reject($model, 'agentId', 'An agent is required when AI is enabled.');
            }
            return true;
        }
        // Switching AI off (or leaving a disabled row alone) must work even when the stored agent has since gone stale.
        if (!$enabled && !$isCreate && !$model->hasChanged('agentId')) {
            return true;
        }
        $agent = $this->findAgent($agentId);
        if (!$agent) {
            return $this->reject($model, 'agentId', 'agentId must be an existing agent.');
        }
        if (!$this->isLive($agent)) {
            return $this->reject($model, 'agentId', 'The agent is not live.');
        }
        if (!self::isDelegable($agent->delegationScopes ?? null)) {
            return $this->reject($model, 'agentId', 'The agent is not delegable (it has no delegation scopes).');
        }
        $workspaceId = (string) ($project->workspaceId ?? '');
        if ($workspaceId === '' || (string) ($agent->workspaceId ?? '') !== $workspaceId) {
            return $this->reject($model, 'agentId', "The agent must belong to the project's workspace.");
        }
        return true;
    }

    /**
     * Delegable means a non-empty delegationScopes: not null, '', '[]' or an empty list.
     *
     * @param  mixed $scopes
     * @return bool
     */
    public static function isDelegable($scopes)
    {
        if (is_array($scopes)) {
            return count($scopes) > 0;
        }
        return is_string($scopes) && trim($scopes) !== '' && trim($scopes) !== '[]';
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    public static function isOn($value)
    {
        if (is_string($value)) {
            $value = strtolower(trim($value));
        }
        return !in_array($value, [false, 0, '0', 'f', 'false', 'off', 'no', 'n', null, ''], true);
    }

    /**
     * An agent is live when its user is not deleted and the account is active or invited.
     *
     * @param  object $agent
     * @return bool
     */
    protected function isLive($agent)
    {
        $user = $this->findAgentUser($agent);
        return $user && in_array(strtolower((string) $user->accountStatus), self::LIVE_STATUSES, true);
    }

    /**
     * @param  ModelInterface $model
     * @return Project|null
     */
    protected function findProject($model)
    {
        $projectId = $model->projectId ?? null;
        if (!is_string($projectId) || $projectId === '') {
            return null;
        }
        $project = Project::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => $projectId],
        ]);
        return $project ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @return Projectai|null
     */
    protected function findOtherForProject($model)
    {
        $row = Projectai::findFirst([
            'conditions' => 'projectId = :projectId: AND deleted = false',
            'bind' => ['projectId' => $model->projectId],
        ]);
        return $row ?: null;
    }

    /**
     * @param  string $agentId
     * @return Agent|null
     */
    protected function findAgent($agentId)
    {
        $agent = Agent::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $agentId],
        ]);
        return $agent ?: null;
    }

    /**
     * @param  object $agent
     * @return User|null
     */
    protected function findAgentUser($agent)
    {
        $user = User::findFirst([
            'conditions' => "id = :id: AND deleted = 0 AND type = 'agent'",
            'bind' => ['id' => $agent->userId],
        ]);
        return $user ?: null;
    }

    /**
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
