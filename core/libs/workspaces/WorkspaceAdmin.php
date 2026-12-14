<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workspaces;

use Phalcon\Di\Di;

/**
 * Who counts as a workspace admin: whoever the request's ACL allows
 * `workspace.update` (Workspaces D-003). Outside a request (no ACL loaded:
 * CLI, workflows run by the system) everyone does.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workspaces
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkspaceAdmin
{
    /**
     * Whether the caller may update workspaces.
     *
     * @return bool
     */
    public static function isCaller()
    {
        $di = Di::getDefault();
        if ($di === null || !$di->has('acl')) {
            return true;
        }

        return (bool) $di->get('acl')->isModelActionAllowed('Workspace', 'update');
    }
}
