<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A workflow's statuses. The graph can change in every status: runs execute
 * from the published version they are pinned to, not from the draft.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStatus
{
    public const DRAFT = 'Draft';
    public const ACTIVE = 'Active';
    public const DISABLED = 'Disabled';

    public const ALL = [self::DRAFT, self::ACTIVE, self::DISABLED];

    /**
     * Why the graph of a workflow cannot change, or null when it can: any
     * existing workflow's graph can, whatever its status. A null status
     * means there is no such workflow.
     *
     * @param  string|null $status
     * @return string|null
     */
    public static function graphEditError($status)
    {
        if ($status === null) {
            return 'workflowId must be an existing workflow.';
        }
        return null;
    }
}
