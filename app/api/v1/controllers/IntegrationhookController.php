<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\HookUrl;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Integrations\Webhooks\WebhookIntake;
use Gaia\Libraries\Integrations\Webhooks\WebhookRefused;
use Gaia\Libraries\Integrations\Webhooks\WebhookTargets;
use Gaia\Libraries\Integrations\Webhooks\WebhookUnreadable;

/**
 * The webhook endpoint (Integrations D-007, PP-009): `POST /api/v1/integrationhook?connection=<id>&secret=<secret>`
 * with the external system's raw body. It takes no token, like Serviceenrollment: the hook secret in the URL and the
 * connector's signature check stand in for one. A refused delivery is 401, whatever the reason; a body over the
 * connector's limit is 413 and one its connector cannot read is 400. An accepted delivery is 202 with
 * `meta.status` stored, duplicate or ignored (an event type the connector does not declare). WebhookTargets finds the
 * connection and WebhookIntake verifies and stores the delivery; this controller only reads the request and shapes
 * the answer.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Controller
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationhookController extends RestController
{
    /**
     * The one answer to every refused delivery.
     */
    public const REFUSED = 'The webhook delivery was refused.';

    /**
     * A delivery needs no token.
     * @var array
     */
    protected $anonymousActions = array('post');

    /**
     * Take in one delivery.
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\UnAuthorized
     * @throws \Gaia\Exception\PayloadTooLarge
     * @throws \Gaia\Exception\BadRequest
     */
    public function postAction()
    {
        $connectionId = $this->queryText(HookUrl::CONNECTION);
        try {
            $target = $this->targets()->target($connectionId, $this->queryText(HookUrl::SECRET));
            $body = $this->readBody($target->maxBodyBytes());
            $status = $this->intake()->accept($target, new WebhookRequest($this->request->getHeaders(), $body));
        } catch (WebhookRefused $e) {
            $this->logRefusal($connectionId, $e->reason());
            throw new \Gaia\Exception\UnAuthorized(self::REFUSED);
        } catch (WebhookUnreadable $e) {
            throw new \Gaia\Exception\BadRequest($e->getMessage());
        }

        $this->response->setStatusCode(202, 'Accepted');
        return $this->returnResponse(['meta' => ['status' => $status]]);
    }

    /**
     * A query parameter as text; anything else (missing, or a list such as `connection[]=`) is empty, which is refused.
     * @param string $name
     * @return string
     */
    private function queryText($name)
    {
        $value = $this->request->getQuery($name);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The raw body, read no further than the limit.
     * @param int $maxBytes
     * @return string
     * @throws \Gaia\Exception\PayloadTooLarge
     */
    private function readBody($maxBytes)
    {
        $tooLarge = new \Gaia\Exception\PayloadTooLarge("The webhook body is larger than {$maxBytes} bytes.");
        $length = $this->request->getHeader('Content-Length');
        if (ctype_digit((string) $length) && (int) $length > $maxBytes) {
            throw $tooLarge;
        }
        $stream = fopen('php://input', 'rb');
        $body = $stream === false ? '' : (string) stream_get_contents($stream, $maxBytes + 1);
        if ($stream !== false) {
            fclose($stream);
        }
        if (strlen($body) > $maxBytes) {
            throw $tooLarge;
        }

        return $body;
    }

    /**
     * Why a delivery was refused, for operators; never the secret.
     * @param string $connectionId
     * @param string $reason
     * @return void
     */
    private function logRefusal($connectionId, $reason)
    {
        global $logger;

        if ($logger) {
            // Only an id-shaped value is logged: a free-form one could forge log lines or be a misplaced secret.
            $logged = preg_match('/^[A-Za-z0-9-]{1,64}$/', $connectionId) === 1 ? $connectionId : 'invalid';
            $logger->info('webhook delivery refused', ['connectionId' => $logged, 'reason' => $reason]);
        }
    }

    /**
     * @return WebhookTargets
     */
    protected function targets()
    {
        return new WebhookTargets();
    }

    /**
     * @return WebhookIntake
     */
    protected function intake()
    {
        return new WebhookIntake();
    }
}
