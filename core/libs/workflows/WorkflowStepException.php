<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A workflow step could not be carried out. The message is stored as the
 * step's error, so it says what to fix in the workflow or the data. A
 * subclass may add outputs the failed step reports next to its class and
 * message (Workflows D-008).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepException extends \RuntimeException
{
    /**
     * What the failed step reports besides its class and message, which they never replace.
     *
     * @return array
     */
    public function outputs()
    {
        return [];
    }
}
