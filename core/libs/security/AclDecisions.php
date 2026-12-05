<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

/**
 * The actor's resolved decision for every module action in the permission
 * catalog (RBAC D-081), so clients read Gaia's answer instead of resolving
 * permission rows themselves.
 *
 * Each decision is `Acl::isActionAllowed()`: the token scope (D-064) and the
 * actor's permission rows under the configured resolution mode (D-014),
 * missing rows and several roles included. Record scope, authorization groups,
 * permission maps and closed resources are applied by Gaia per request and are
 * not part of these decisions.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclDecisions
{
    /**
     * The request's ACL, already loaded for the actor.
     *
     * @var Acl
     */
    private $acl;

    /**
     * The module action catalog (`system.acl.moduleActions`).
     *
     * @var array
     */
    private $moduleActions;

    /**
     * @param Acl   $acl           The request's ACL, loaded for the actor.
     * @param array $moduleActions The catalog: a list of `['module' => ..., 'actions' => [['resourceName' => ...], ...]]`.
     */
    public function __construct(Acl $acl, array $moduleActions)
    {
        $this->acl = $acl;
        $this->moduleActions = $moduleActions;
    }

    /**
     * Allowed or not, per catalog module and action, both sorted by name.
     *
     * @return array<string, array<string, bool>> e.g. ['issue' => ['create' => true, 'delete' => false]]
     */
    public function resolve()
    {
        $decisions = [];
        foreach ($this->resourceNames() as $resourceName) {
            list($module, $action) = explode('.', $resourceName, 2);
            $decisions[$module][$action] = $this->acl->isActionAllowed($resourceName);
        }

        ksort($decisions, SORT_STRING);
        foreach ($decisions as $module => $actions) {
            ksort($actions, SORT_STRING);
            $decisions[$module] = $actions;
        }

        return $decisions;
    }

    /**
     * The catalog's `{module}.{action}` resource names, each once.
     *
     * @return string[]
     */
    private function resourceNames()
    {
        $names = [];
        foreach ($this->moduleActions as $moduleDefinition) {
            if (empty($moduleDefinition['actions']) || !is_array($moduleDefinition['actions'])) {
                continue;
            }
            foreach ($moduleDefinition['actions'] as $actionDefinition) {
                $resourceName = $actionDefinition['resourceName'] ?? null;
                if (is_string($resourceName) && preg_match('/^[^.]+\.[^.]+$/', $resourceName)) {
                    $names[$resourceName] = true;
                }
            }
        }

        return array_keys($names);
    }
}
