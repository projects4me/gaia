<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCaps;
use Gaia\MVC\Models\Workspace;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Keeps the runtime's concurrency cap of the external lane in line with a saved connection or workspace
 * (Integrations D-006): after the save, in its transaction, {@see RuntimeKeyCaps} writes the effective cap of
 * connection:<id> or workspace:<id>, and clears it when the record is deleted. A connection's key is also held or
 * released to match its status and circuit ({@see ConnectionKeyHolds}, D-009): paused or disabled holds it, saved
 * active releases it (unless its circuit is open).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class runtimeKeyCapsBehavior extends Behavior implements BehaviorInterface
{
    /**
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
     * @return void
     */
    protected function afterSave($model)
    {
        $caps = $this->caps();
        if ($model instanceof Workspace) {
            $caps->syncWorkspace($model);
        } else {
            $caps->syncConnection($model);
            $this->holds()->sync([(string) $model->readAttribute('id')]);
        }
    }

    /**
     * @return RuntimeKeyCaps
     */
    protected function caps()
    {
        return RuntimeKeyCaps::onSharedConnection();
    }

    /**
     * @return ConnectionKeyHolds
     */
    protected function holds()
    {
        return ConnectionKeyHolds::onSharedConnection();
    }
}
