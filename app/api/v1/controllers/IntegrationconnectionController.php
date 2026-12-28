<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Integrations\HookUrl;
use Gaia\Libraries\Integrations\IssuedHookSecrets;
use Gaia\Libraries\Limits\EffectiveLimitsMeta;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Serviceusers\ConnectionServiceUser;
use Gaia\Libraries\Utils\TransactionScope;
use Gaia\MVC\Models\Integrationconnection;

/**
 * Integration connection controller (Integrations D-002): standard CRUD. Credentials are masked in every response
 * this controller sends: a client sees which secrets are set, never a value. Saving a connection creates or renames
 * its service user (IntegrationServiceUserComponent) and deleting one deactivates it, in the same transaction
 * (Integrations D-004). When a create, or a PATCH with `hookSecret: null`, makes a new webhook secret, that response
 * shows it once, as `hookSecret` and as the connection's `hookUrl`, a path on this API (Integrations D-007).
 * A reset also marks the connection's remote webhooks failed, in the same transaction (Integrations D-016).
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
     * Update one connection. `hookSecret: null` in the body asks for a new webhook secret, which this response shows
     * once; only this action takes that request, so a collection update or a POST cannot reset the secret unseen.
     *
     * @return \Phalcon\Http\Response
     */
    public function patchAction()
    {
        // The record RestController::patchAction saves is the body's data.id (the PATCH route has no named id).
        $attributes = $this->extractRequestAttributes();
        $id = trim((string) ($attributes['id'] ?? ''));
        if ($id === '' || !array_key_exists('hookSecret', $attributes) || $attributes['hookSecret'] !== null) {
            return parent::patchAction();
        }
        $this->issuedHookSecrets()->requestReset($id);
        $connection = Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $id],
        ]);
        if (!$connection) {
            return parent::patchAction();
        }

        // A reset also marks the connection's remote webhooks failed (Integrations D-016): both or neither.
        return (new TransactionScope($connection->getWriteConnection()))->run(function () {
            return parent::patchAction();
        }, function ($response) {
            return (int) $response->getStatusCode() === 200;
        });
    }

    /**
     * Mask the credentials in every response this controller sends, show a webhook secret made by this request and
     * add each connection's effective limits (Limits D-002).
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        $data = EffectiveLimitsMeta::addTo($data, 'integrationconnection', LimitDefinition::LAYER_CONNECTION);

        return parent::returnResponse($this->withIssuedHookSecret(ConnectionDocumentMasker::maskDocument($data)));
    }

    /**
     * @param  array $document
     * @return array
     */
    private function withIssuedHookSecret(array $document)
    {
        if (!isset($document['data']['id'], $document['data']['attributes']) || !is_array($document['data']['attributes'])) {
            return $document;
        }
        $id = trim((string) $document['data']['id']);
        $secret = $this->issuedHookSecrets()->take($id);
        if ($secret !== null) {
            $document['data']['attributes']['hookSecret'] = $secret;
            $document['data']['attributes']['hookUrl'] = HookUrl::build($id, $secret);
        }

        return $document;
    }

    /**
     * @return IssuedHookSecrets
     */
    private function issuedHookSecrets()
    {
        return $this->getDI()->getShared(IssuedHookSecrets::SERVICE);
    }
}
