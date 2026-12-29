<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Integrationoptionlist Controller: request (create) and read the choices of an operation's input field on a connection
 * (Integrations D-026). The fetch is queued as an `integration.options` job in the save's transaction; the result is read
 * back with GET.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationoptionlistController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('OptionListQueue');
}
