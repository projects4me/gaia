<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

/**
 * An agent stand-in for the agentAiCoverageBehavior tests: attributes, a
 * snapshot, and the fields of the messages the behavior appends.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
#[\AllowDynamicProperties]
class AgentAiCoverageFakeModel extends \Phalcon\Mvc\Model
{
    public $id;
    public $userId;
    public $workspaceId;
    public $delegationScopes;
    public $aiAllProjects;
    public $name;
    public $deleted;
    public $isDeleting = false;

    /**
     * @var array
     */
    public $messages = [];

    /**
     * @var array|null
     */
    private $fakeSnapshot;

    /**
     * @param  array      $attributes
     * @param  array|null $snapshot
     * @return self
     */
    public static function make(array $attributes, $snapshot = null)
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach ($attributes + ['id' => 'agent-1', 'delegationScopes' => '["doc.get"]'] as $name => $value) {
            $model->$name = $value;
        }
        $model->fakeSnapshot = $snapshot;
        return $model;
    }

    public function readAttribute(string $attribute)
    {
        return $this->$attribute ?? null;
    }

    public function writeAttribute(string $attribute, $value): void
    {
        $this->$attribute = $value;
    }

    public function appendMessage(\Phalcon\Messages\MessageInterface $message): \Phalcon\Mvc\ModelInterface
    {
        $this->messages[] = $message->getField();
        return $this;
    }

    public function getSnapshotData(): array
    {
        return $this->fakeSnapshot ?? [];
    }
}
