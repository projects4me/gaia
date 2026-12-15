<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Agents\WorkspaceAiCoverage;
use Gaia\Libraries\Utils\Savepoint;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * A project's AI settings follow its workspace's AI-for-all-projects agent
 * (Docs D-019): a new project is covered by it, and a moved project leaves an
 * agent from elsewhere and is covered by the new workspace's. The project's
 * write never depends on it: the work runs in a savepoint of the save's
 * transaction, and a failure is logged. The rows are {@see WorkspaceAiCoverage}'s.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class projectAiCoverageBehavior extends Behavior implements BehaviorInterface
{
    const SAVEPOINT = 'project_ai_coverage';

    /**
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if ($eventType === 'afterCreate') {
            $this->follow($model, function ($coverage) use ($model) {
                return $coverage->projectJoined($model->id ?? null, $model->workspaceId ?? null);
            });
        } elseif ($eventType === 'afterUpdate' && method_exists($model, 'movedFrom') && $model->movedFrom() !== false) {
            $from = $model->movedFrom();
            $this->follow($model, function ($coverage) use ($model, $from) {
                return $coverage->projectMoved($model->id ?? null, $from, (string) ($model->workspaceId ?? ''));
            });
        }
        return null;
    }

    /**
     * @param  ModelInterface $model
     * @param  callable       $work  Given the coverage, returns null or why it failed
     * @return void
     */
    protected function follow($model, callable $work)
    {
        global $logger;

        $coverage = $this->coverage();
        $error = $this->savepoint($model)->run(function () use ($work, $coverage) {
            return $work($coverage);
        });
        if ($error !== null && $logger) {
            $logger->error('projectAiCoverageBehavior | ' . $error);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return Savepoint
     */
    protected function savepoint($model)
    {
        return new Savepoint($model->getWriteConnection(), self::SAVEPOINT);
    }

    /**
     * @return WorkspaceAiCoverage
     */
    protected function coverage()
    {
        return new WorkspaceAiCoverage();
    }
}
