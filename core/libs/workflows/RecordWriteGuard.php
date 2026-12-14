<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Whether the user making a request may change a record's fields, by that
 * user's own permissions: what a user task's form writes on the record is
 * the assignee's change, not the workflow's.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RecordWriteGuard
{
    /**
     * @param  string $model  e.g. Issue.
     * @param  string $id
     * @param  array  $values field => value.
     * @return void
     * @throws ActorStepRefusal 403 when the user may not, 404 when the record is hidden from them.
     */
    public function assertMayUpdate($model, $id, array $values);
}
