<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Limits\EffectiveLimitsMeta;
use Gaia\Libraries\Limits\LimitDefinition;

/**
 * Workflow Controller
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('WorkflowSchedules', 'LoadConfirmation');

    /**
     * Add each workflow's effective limits to every response this controller sends (Limits D-002).
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse(
            EffectiveLimitsMeta::addTo($data, 'workflow', LimitDefinition::LAYER_WORKFLOW)
        );
    }
}
