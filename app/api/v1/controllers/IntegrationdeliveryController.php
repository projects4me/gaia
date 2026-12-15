<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Runtime\JobRedactor;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;

/**
 * Integration delivery controller (Integrations D-006): read-only (the routes allow GET only). A delivery is read by
 * a workspace admin: workspace.update on top of integrationdelivery.get, the rule connections are written by (403
 * otherwise). An included connection's credentials and job's payload are masked as their own controllers mask them.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationdeliveryController extends RestController
{
    public const NOT_ALLOWED = 'Only a workspace admin may read integration deliveries.';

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
     * Mask included connections' credentials and jobs' payloads.
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        return parent::returnResponse((new JobRedactor())->document(ConnectionDocumentMasker::maskDocument($data)));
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
