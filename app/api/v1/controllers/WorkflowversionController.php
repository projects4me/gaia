<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Workflowversion Controller: list, get and publish (create) workflow versions (Workflows D-001).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowversionController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('WorkflowPublish', 'LoadConfirmation');
}
