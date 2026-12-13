<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Clock tick controller: Hermes posts its heartbeat (Schedules D-002). The
 * resource is closed to users (`acl.users` false, Rbac D-077), so it
 * publishes no permission in the role catalog. It does nothing besides
 * recording the tick: the endpoint is on the clock's fast path.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClocktickController extends RestController
{
    /**
     * Keep clocktick.* out of the permission catalog: no role may grant it.
     *
     * @var bool
     */
    protected $aclAllowed = false;
}
