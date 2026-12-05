<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Security\Acl;
use Gaia\Libraries\Security\AclDecisions;
use Phalcon\Events\Event;

/**
 * Adds the actor's resolved ACL decisions (`aclDecisions`, RBAC D-081) to the
 * actor's own user record when it is read (`GET /api/v1/user/me` or by id).
 * Other users' records, lists and service tokens are left as they are.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclDecisionsComponent
{
    /**
     * The attribute the decisions are returned in.
     */
    public const ATTRIBUTE = 'aclDecisions';

    /**
     * @param Event $event
     * @param \Gaia\Core\MVC\REST\Controllers\RestController $controller
     * @return void
     */
    public function afterRead(Event $event, $controller)
    {
        if (!$this->readsOwnRecord($controller)) {
            return;
        }

        $di = $controller->getDI();
        if (!$di->has('acl')) {
            return;
        }

        $acl = $di->get('acl');
        if (!$acl instanceof Acl) {
            return;
        }

        $decisions = new AclDecisions($acl, $this->moduleActions());
        $controller->finalData['data']['attributes'][self::ATTRIBUTE] = $decisions->resolve();
    }

    /**
     * The configured module action catalog (`system.acl.moduleActions`).
     *
     * @return array
     */
    private function moduleActions()
    {
        global $settings;

        $moduleActions = $settings['system']['acl']['moduleActions'] ?? [];
        if (is_object($moduleActions) && method_exists($moduleActions, 'toArray')) {
            $moduleActions = $moduleActions->toArray();
        }

        return is_array($moduleActions) ? $moduleActions : [];
    }

    /**
     * Whether the response is one record and it is the current user's.
     *
     * @param  object $controller
     * @return bool
     */
    private function readsOwnRecord($controller)
    {
        global $currentUser;

        $resource = $controller->finalData['data'] ?? null;
        if (!is_array($resource) || !isset($resource['id'])) {
            return false;
        }

        return isset($currentUser->id)
            && (string) $currentUser->id !== ''
            && (string) $resource['id'] === (string) $currentUser->id;
    }
}
