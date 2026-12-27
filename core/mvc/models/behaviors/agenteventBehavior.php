<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockHandOffs;
use Gaia\Libraries\Agents\Blocks\AgentBlockReferences;
use Gaia\Libraries\Agents\Blocks\AgentBlockText;
use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Agents\RuntimeAgents;
use Gaia\MVC\Models\Agentevent;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Checks and completes an agent event (Agent runtime D-001). An event a block writes (AgentEvents) is taken as it
 * is, with `at` stamped. An event a runtime posts comes from a runtime (the stamped `serviceClientId`) for an agent
 * it serves, on a live issue, and is a hand-off (`handed_off`): the other kinds follow a block's status changes. Its
 * `blockId`, when given, must be a block of the same issue. projectId comes from the issue, `at` is now and the note
 * is cut to 2,000 characters. An event is never changed. After a posted hand-off is saved, the agent's blocks of the
 * issue that are being retried (only its `blockId` when given) are resolved as retried_ok (AgentBlockHandOffs, D-004),
 * in the event's transaction.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class agenteventBehavior extends Behavior implements BehaviorInterface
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
        switch ($eventType) {
            case 'beforeValidationOnCreate':
                return $this->check($model);
            case 'beforeValidationOnUpdate':
                return $this->reject($model, 'id', 'An agent event cannot be changed.');
            case 'afterCreate':
                $this->afterHandOff($model);
                return null;
        }

        return null;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function check($model)
    {
        $model->at = gmdate('Y-m-d H:i:s');
        $model->deleted = 0;
        if ($model instanceof Agentevent && $model->isWrittenForBlock()) {
            return true;
        }

        $text = $this->text();
        $clientId = $text->id($model->serviceClientId ?? null);
        if ($clientId === '') {
            return $this->reject($model, 'agentId', 'Only a runtime posts an agent event.');
        }
        if (!in_array($model->kind ?? null, V::REPORTED_EVENT_KINDS, true)) {
            return $this->reject(
                $model,
                'kind',
                'kind must be ' . implode(', ', V::REPORTED_EVENT_KINDS) . '; the other kinds follow an agent block.'
            );
        }
        $agentId = $text->id($model->agentId ?? null);
        if (!$this->runtimeAgents()->serves($clientId, $agentId)) {
            return $this->reject($model, 'agentId', 'agentId must be an agent this runtime serves.');
        }
        $issueId = $text->id($model->issueId ?? null);
        $projectId = $this->references()->projectOfIssue($issueId);
        if ($projectId === null) {
            return $this->reject($model, 'issueId', 'issueId must be an existing issue.');
        }
        $blockId = $text->id($model->blockId ?? null);
        if ($blockId !== '' && !$this->references()->isBlockOfIssue($blockId, $issueId)) {
            return $this->reject($model, 'blockId', 'blockId must be an agent block of the issue.');
        }

        $model->agentId = $agentId;
        $model->issueId = $issueId;
        $model->projectId = $projectId;
        $model->blockId = $blockId === '' ? null : $blockId;
        $model->note = $text->note($model->note ?? null);

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return void
     */
    protected function afterHandOff($model)
    {
        if (($model instanceof Agentevent && $model->isWrittenForBlock()) || ($model->kind ?? null) !== V::EVENT_HANDED_OFF) {
            return;
        }
        $blockId = ($model->blockId ?? '') !== '' ? (string) $model->blockId : null;
        $this->handOffs()->resolveRetried((string) $model->issueId, (string) $model->agentId, $blockId);
    }

    /**
     * @return AgentBlockHandOffs
     */
    protected function handOffs(): AgentBlockHandOffs
    {
        return new AgentBlockHandOffs();
    }

    /**
     * @return AgentBlockText
     */
    protected function text(): AgentBlockText
    {
        return new AgentBlockText();
    }

    /**
     * @return AgentBlockReferences
     */
    protected function references(): AgentBlockReferences
    {
        return new AgentBlockReferences();
    }

    /**
     * @return RuntimeAgents
     */
    protected function runtimeAgents(): RuntimeAgents
    {
        return new RuntimeAgents();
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
