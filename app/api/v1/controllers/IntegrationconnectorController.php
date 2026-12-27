<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorRegistry;

/**
 * Integration Connector Controller
 *
 * Read-only catalog for the Integrations admin UI and the workflow editor: `GET /api/v1/integrationconnector`
 * lists every registered connector version with its configuration fields, operations and triggers (see
 * `ConnectorCatalog`). Reading it needs `integrationconnector.get`.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationconnectorController extends RestController
{
    private const LIST_ONLY = 'Integration connectors are read as a list.';

    /**
     * Only the list is exposed; both GET routes are checked against integrationconnector.get.
     *
     * @var array $aclMap
     */
    protected $aclMap = array(
        'get' => array(
            'action' => 'get',
            'controllerAction' => 'getAction',
        ),
        'list' => array(
            'action' => 'get',
            'controllerAction' => 'listAction',
        ),
    );

    /**
     * Every connector version, as a JSON:API collection whose ids are `<key>:<version>`.
     *
     * @return \Phalcon\Http\Response
     */
    public function listAction()
    {
        $catalog = new ConnectorCatalog($this->getDI()->getShared(ConnectorRegistry::SERVICE));
        $data = array();
        foreach ($catalog->all() as $connector) {
            $data[] = array(
                'type' => 'integrationconnector',
                'id' => $connector['key'] . ':' . $connector['version'],
                'attributes' => $connector,
            );
        }

        return $this->returnResponse(array(
            'data' => $data,
            'meta' => array(
                'count' => count($data),
                'links' => array('self' => $this->request->getURI()),
            ),
        ));
    }

    /**
     * Ids hold a colon, which the id route doesn't take: read the list.
     *
     * @throws \Gaia\Exception\ResourceNotFound
     * @return void
     */
    public function getAction()
    {
        throw new \Gaia\Exception\ResourceNotFound(self::LIST_ONLY);
    }
}
