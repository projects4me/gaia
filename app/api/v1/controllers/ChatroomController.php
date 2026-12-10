<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Chat rooms Controller: direct and group threads of a project.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ChatroomController extends RestController
{
    /**
     * The components used by this controller. ChatroomLiveEvents sends
     * chatroom.created to the founders from the model, so it doesn't rely on
     * ThreadParticipants having created their Converser rows first (D-014).
     *
     * @var $uses
     * @type array
     */
    public $uses = array('ThreadParticipants', 'Notification', 'Events\\ChatroomLiveEvents');
}
