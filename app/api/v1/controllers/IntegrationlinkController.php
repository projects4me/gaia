<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;

/**
 * Integration link controller (Integrations D-013): read-only (the routes allow GET only). A link is read by a
 * workspace admin: workspace.update on top of integrationlink.get, as deliveries are (D-006; 403 otherwise). An
 * included connection's credentials are masked as its own controller masks them.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationlinkController extends RestController
{
    public const NOT_ALLOWED = 'Only a workspace admin may read integration links.';

    /**
     * {@inheritdoc}
     */
    public function getAction()
    {
        $this->authorizeRead();

        return parent::getAction();
    }

    /**
     * {@inheritdoc}
     */
    public function listAction()
    {
        $this->authorizeRead();

        return parent::listAction();
    }

    /**
     * {@inheritdoc}
     */
    public function relatedAction()
    {
        $this->authorizeRead();

        return parent::relatedAction();
    }

    /**
     * Mask included connections' credentials.
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse(ConnectionDocumentMasker::maskDocument($data));
    }

    /**
     * @return void
     * @throws Access When the caller is not a workspace admin
     */
    private function authorizeRead(): void
    {
        if (!WorkspaceAdmin::isCaller()) {
            throw new Access(self::NOT_ALLOWED);
        }
    }
}
