<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Comments Controller
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CommentController extends RestController
{
    /**
     * Components that this controller uses.
     *
     * @var  $uses
     * @type array
     */
    public $uses = ['Notification', 'Issuemention', 'Events\\ConversationCommentLiveEvents', 'Events\\ChatroomCommentLiveEvents', 'Events\\WorkflowTriggers', 'Events\\WorkflowReplies'];
}
