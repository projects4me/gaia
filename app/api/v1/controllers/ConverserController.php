<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Conversers Controller: the people of a direct or group thread (Chatroom).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConverserController extends RestController
{
    /**
     * The components used by this controller
     *
     * @var $uses
     * @type array
     */
    public $uses = array('Notification', 'Events\\ConverserLiveEvents');
}
