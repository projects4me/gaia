<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookDocumentMasker;

/**
 * Integration webhook controller (Integrations D-016): standard CRUD (GET, POST, DELETE) of the webhooks Gaia
 * registers on a connection's remote system. Every response it sends drops the handshake secret and masks the secret
 * in the callback URL; an included connection is masked as IntegrationconnectionController masks it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationwebhookController extends RestController
{
    /**
     * Mask the webhook's secrets in every response.
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse(RemoteWebhookDocumentMasker::maskDocument($data));
    }
}
