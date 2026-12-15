<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;

/**
 * Integration connection controller (Integrations D-002): standard CRUD. Credentials are masked in every response
 * this controller sends: a client sees which secrets are set, never a value.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationconnectionController extends RestController
{
    /**
     * Mask the credentials in every response this controller sends.
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse(ConnectionDocumentMasker::maskDocument($data));
    }
}
