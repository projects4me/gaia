<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Runtime overdue controller: the observability service reads the overdue
 * expectations of the runtime (Clock D-004). The resource is read-only and
 * closed to users (`acl.users` false, Rbac D-077), so it publishes no
 * permission in the role catalog.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeoverdueController extends RestController
{
    /**
     * Keep runtimeoverdue.* out of the permission catalog: no role may grant it.
     *
     * @var bool
     */
    protected $aclAllowed = false;
}
