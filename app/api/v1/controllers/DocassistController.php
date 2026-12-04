<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Exception\ErrorResponse;
use Gaia\Libraries\Docs\DocassistHandoff;
use Gaia\Libraries\Docs\DocassistLimits;

/**
 * Docassist Controller
 *
 * A request over one of the project's rate or budget limits is saved as rejected by docassistBehavior; the create
 * then answers 429 naming the reason, the limit and the Docassist id instead of 201 (Docs D-008).
 *
 * An accepted request (queued) is handed to Clio in Ares once it is stored. Ares taking it answers 202 with only the
 * id and status: generated content never comes back through Gaia. Ares unavailable or refusing it answers 502 and
 * the row is failed with the reason.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistController extends RestController
{
    /**
     * Create a request; one refused over a limit answers 429, one Ares takes 202, one Ares does not take 502.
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
        $status = $created !== null ? ($created->status ?? null) : null;
        if ($status === 'queued') {
            return $this->sendToAres($created);
        }
        $hit = $status === 'rejected' ? ($created->limitHit ?? null) : null;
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

    /**
     * Hand the stored request to Ares and shape the answer from the outcome.
     *
     * @param  \Gaia\MVC\Models\Docassist $created
     * @return \Phalcon\Http\Response
     */
    protected function sendToAres($created)
    {
        $id = (string) $created->id;
        $outcome = $this->handoffService()->send($created);
        if (!$outcome['accepted']) {
            return ErrorResponse::build(502, 'Bad Gateway', [
                'error' => 'badGateway',
                'error_description' => $outcome['reason'] === DocassistHandoff::REFUSED
                    ? 'The AI service refused the request; it is logged as failed.'
                    : 'The AI service is unavailable; the request is logged as failed.',
                'reason' => $outcome['reason'],
                'docassistId' => $id,
            ], [], $this->response);
        }

        $this->response->setStatusCode(202, 'Accepted');
        $this->response->setJsonContent([
            'data' => [
                'type' => 'docassist',
                'id' => $id,
                'attributes' => ['status' => $outcome['status']],
            ],
        ]);
        return $this->response;
    }

    /**
     * @return DocassistHandoff
     */
    protected function handoffService()
    {
        return new DocassistHandoff();
    }
}
