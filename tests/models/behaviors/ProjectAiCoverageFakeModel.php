<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

/**
 * A project stand-in for the projectAiCoverageBehavior tests: an id, a
 * workspace, and the workspace a save is moving it from (false: no move).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
#[\AllowDynamicProperties]
class ProjectAiCoverageFakeModel extends \Phalcon\Mvc\Model
{
    public $id = 'p1';
    public $workspaceId = 'ws-1';

    /**
     * @var string|null|false
     */
    public $from = false;

    /**
     * @param  string|null|false $from
     * @return self
     */
    public static function make($from = false)
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $model->from = $from;
        return $model;
    }

    /**
     * @return string|null|false
     */
    public function movedFrom()
    {
        return $this->from;
    }
}
