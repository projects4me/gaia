<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Integration inbox controller (Integrations D-007): the verified webhook deliveries, read-only. The route allows
 * only GET, and reads are authorized by `workspace.update` through the model's permission map, so only a workspace
 * admin sees them. Rows are written by the webhook endpoint (IntegrationhookController), never through this resource.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationinboxController extends RestController
{
}
