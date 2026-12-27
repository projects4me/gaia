<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockers;
use Gaia\Libraries\Agents\Blocks\BlockerRelease;
use Gaia\Libraries\Issues\IssueDoneStatuses;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Releases the agent blocks that wait for an issue (Agent runtime D-005): when an issue moves into a done status and
 * blocks wait for it as their blocker, the release job (BlockerRelease) is queued in the issue's transaction; its
 * handler moves the blocks to retry_due.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class issueBlockerReleaseBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Whether each issue was done before its change, by model object id; only issues whose status changes are kept.
     *
     * @var array
     */
    private $wasDone = [];

    /**
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if ($eventType === 'beforeValidationOnUpdate') {
            $this->rememberStatus($model);
        } elseif ($eventType === 'afterUpdate') {
            $this->releaseWhenDone($model);
        }

        return null;
    }

    /**
     * @param  ModelInterface $model
     * @return void
     */
    protected function rememberStatus($model)
    {
        $snapshot = $model->getSnapshotData();
        if (!is_array($snapshot)) {
            return;
        }
        $statusId = (string) ($snapshot['statusId'] ?? '');
        $status = (string) ($snapshot['status'] ?? '');
        if ($statusId === (string) $model->readAttribute('statusId') && $status === (string) $model->readAttribute('status')) {
            return;
        }
        $this->wasDone[spl_object_id($model)] = $this->doneStatuses()
            ->isDoneStatus((string) ($snapshot['projectId'] ?? ''), $statusId, $status);
    }

    /**
     * @param  ModelInterface $model
     * @return void
     */
    protected function releaseWhenDone($model)
    {
        $key = spl_object_id($model);
        if (!array_key_exists($key, $this->wasDone)) {
            return;
        }
        $wasDone = $this->wasDone[$key];
        unset($this->wasDone[$key]);
        $issueId = (string) $model->readAttribute('id');
        $isDone = $this->doneStatuses()->isDoneStatus(
            (string) $model->readAttribute('projectId'),
            (string) $model->readAttribute('statusId'),
            (string) $model->readAttribute('status')
        );
        if ($wasDone || !$isDone || !$this->blockers()->hasWaitingBlocks($issueId)) {
            return;
        }
        $this->release()->queue($issueId, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /**
     * @return IssueDoneStatuses
     */
    protected function doneStatuses(): IssueDoneStatuses
    {
        return new IssueDoneStatuses();
    }

    /**
     * @return AgentBlockers
     */
    protected function blockers(): AgentBlockers
    {
        return new AgentBlockers();
    }

    /**
     * @return BlockerRelease
     */
    protected function release(): BlockerRelease
    {
        $db = \Phalcon\Di\Di::getDefault()->getShared('db');

        return new BlockerRelease(new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
    }
}
