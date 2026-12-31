<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Issues\IssuePriorities;

/**
 * Issue Priority Controller
 *
 * Read-only catalog for the issue forms and the workflow editor: `GET /api/v1/issuepriority` lists the priorities
 * in order with their label and sort order (see `IssuePriorities`); `GET /api/v1/issuepriority/{key}` reads one.
 * Reading it needs `issuepriority.get`.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssuepriorityController extends RestController
{
    /**
     * Both GET routes are checked against issuepriority.get.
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
     * Every priority, as a JSON:API collection whose ids are the priority keys.
     *
     * @return \Phalcon\Http\Response
     */
    public function listAction()
    {
        $data = array();
        foreach ((new IssuePriorities())->all() as $priority) {
            $data[] = $this->resource($priority);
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
     * One priority by key.
     *
     * @throws \Gaia\Exception\ResourceNotFound
     * @return \Phalcon\Http\Response
     */
    public function getAction()
    {
        $priority = (new IssuePriorities())->find((string) $this->dispatcher->getParam('id'));
        if ($priority === null) {
            throw new \Gaia\Exception\ResourceNotFound('Issue priority not found.');
        }

        return $this->returnResponse(array(
            'data' => $this->resource($priority),
            'meta' => array('links' => array('self' => $this->request->getURI())),
        ));
    }

    /**
     * @param  array $priority
     * @return array
     */
    private function resource(array $priority): array
    {
        return array(
            'type' => 'issuepriority',
            'id' => $priority['key'],
            'attributes' => array('label' => $priority['label'], 'sortOrder' => $priority['sortOrder']),
        );
    }
}
