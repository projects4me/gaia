<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Runtime lane controller: the observability service reads the state of each
 * runtime lane (queue depth, lag, dead jobs; PP-007). The resource is
 * read-only and closed to users (`acl.users` false, Rbac D-077), so it
 * publishes no permission in the role catalog.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimelaneController extends RestController
{
    /**
     * Keep runtimelane.* out of the permission catalog: no role may grant it.
     *
     * @var bool
     */
    protected $aclAllowed = false;
}
