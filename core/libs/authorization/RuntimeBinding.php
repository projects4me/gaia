<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Authorization;

/**
 * A rule for a record's `runtimeId`: the service client the record is bound
 * to (a workspace, RBAC D-073; an agent, RBAC D-080). Checked as the record is
 * saved by a runtime binding behaviour.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Authorization
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RuntimeBinding
{
    /**
     * Why the service client cannot be bound, or null when it can. An empty
     * value (no binding) is always allowed.
     *
     * @param  mixed $runtimeId
     * @return string|null
     */
    public function bindingError($runtimeId);

    /**
     * Whether the save sets or changes the binding, so it must be checked.
     *
     * @param  array|null $snapshot  The stored row, null for a new record
     * @param  mixed      $runtimeId The value being saved
     * @return bool
     */
    public function isChange($snapshot, $runtimeId);
}
