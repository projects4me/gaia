<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Exception\ErrorResponse;
use Gaia\Libraries\Docs\DocassistLimits;

/**
 * Docassist Controller
 *
 * A request over one of the project's rate or budget limits is saved as rejected by docassistBehavior; the create
 * then answers 429 naming the reason, the limit and the Docassist id instead of 201 (Docs D-008).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistController extends RestController
{
    /**
     * Create a request; one refused over a limit answers 429.
     *
     * @return \Phalcon\Http\Response
     */
    public function postAction()
    {
        $created = null;
        $this->eventsManager->attach('rest:afterCreate', function ($event, $controller, $model) use (&$created) {
            $created = $model;
        });

        $response = parent::postAction();
        $hit = $created !== null && ($created->status ?? null) === 'rejected' ? ($created->limitHit ?? null) : null;
        if (!is_array($hit)) {
            return $response;
        }

        return ErrorResponse::build(429, 'Too Many Requests', [
            'error' => 'tooManyRequests',
            'error_description' => DocassistLimits::describe($hit),
            'reason' => $hit['reason'],
            'limit' => $hit['limit'],
            'docassistId' => (string) $created->id,
        ], [], $this->response);
    }
}
