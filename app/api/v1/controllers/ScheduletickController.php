<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Schedule tick controller: Hermes posts and reads ticks (Schedules D-001).
 * The resource is closed to users (`acl.users` false, Rbac D-077), so it
 * publishes no permission in the role catalog.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduletickController extends RestController
{
    /**
     * Keep scheduletick.* out of the permission catalog: no role may grant it.
     *
     * @var bool
     */
    protected $aclAllowed = false;

    /**
     * Components that this controller uses: the registered handler runs once a
     * tick is persisted.
     *
     * @var array
     */
    public $uses = array('Schedules\\ScheduleDispatch');
}
