<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Serviceusers\ConnectionServiceUser;
use Gaia\Libraries\Utils\TransactionScope;
use Gaia\MVC\Models\Integrationconnection;

/**
 * Integration connection controller (Integrations D-002): standard CRUD. Credentials are masked in every response
 * this controller sends: a client sees which secrets are set, never a value. Saving a connection creates or renames
 * its service user (IntegrationServiceUserComponent) and deleting one deactivates it, in the same transaction
 * (Integrations D-004).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationconnectionController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('IntegrationServiceUser');

    /**
     * Delete the connection and deactivate its service user in one transaction.
     *
     * @return \Phalcon\Http\Response
     */
    public function deleteAction()
    {
        $connection = Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => (string) $this->id],
        ]);
        if (!$connection) {
            return parent::deleteAction();
        }
        $serviceUserId = (string) $connection->serviceUserId;

        return (new TransactionScope($connection->getWriteConnection()))->run(function () use ($serviceUserId) {
            $response = parent::deleteAction();
            if ((int) $response->getStatusCode() === 200) {
                (new ConnectionServiceUser())->deactivate($serviceUserId);
            }
            return $response;
        }, function ($response) {
            return (int) $response->getStatusCode() === 200;
        });
    }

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
