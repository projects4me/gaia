<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\HookUrl;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Integrations\Webhooks\WebhookHandshakes;
use Gaia\Libraries\Integrations\Webhooks\WebhookIntake;
use Gaia\Libraries\Integrations\Webhooks\WebhookIntakeResult;
use Gaia\Libraries\Integrations\Webhooks\WebhookRefused;
use Gaia\Libraries\Integrations\Webhooks\WebhookRegistrations;
use Gaia\Libraries\Integrations\Webhooks\WebhookTargets;
use Gaia\Libraries\Integrations\Webhooks\WebhookUnreadable;

/**
 * The webhook endpoint (Integrations D-007, PP-009): `POST /api/v1/integrationhook?connection=<id>&secret=<secret>`
 * with the external system's raw body. It takes no token, like Serviceenrollment: the hook secret in the URL and the
 * connector's signature check stand in for one. A refused delivery is 401, whatever the reason; a body over the
 * connector's limit is 413 and one its connector cannot read is 400. An accepted delivery is 202 with the counts of
 * its events in `meta.stored`, `meta.duplicate` and `meta.ignored` (an event type the connector does not declare), and
 * for a delivery of one event (not a batch, D-019) that event's `meta.status`. WebhookTargets finds the
 * connection and WebhookIntake verifies and stores the delivery; this controller only reads the request and shapes
 * the answer.
 *
 * Handshakes (D-018): `HEAD` on the same URL is 200 with no body once WebhookTargets accepts the connection and
 * secret (Trello's check), else 401. Before a POST goes to WebhookIntake, WebhookHandshakes asks a connector that
 * implements WebhookHandshake whether it is a handshake (a monday.com challenge, Asana's X-Hook-Secret); its reply is
 * sent as it is and nothing goes to the inbox. Both get a WebhookContext from WebhookRegistrations: the connection's
 * active registrations and the Integrationwebhook the request names in its `webhook` query value.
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
    protected $anonymousActions = array('post', 'head');

    /**
     * Answer a check of the hook URL: 200 with no body when the connection and secret are right.
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\UnAuthorized
     */
    public function headAction()
    {
        $connectionId = $this->queryText(HookUrl::CONNECTION);
        try {
            $this->targets()->target($connectionId, $this->queryText(HookUrl::SECRET));
        } catch (WebhookRefused $e) {
            $this->logRefusal($connectionId, $e->reason());
            throw new \Gaia\Exception\UnAuthorized(self::REFUSED);
        }

        $this->response->setStatusCode(200, 'OK');
        $this->response->setContent('');
        return $this->response;
    }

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
            $request = new WebhookRequest(
                $this->request->getHeaders(),
                $this->readBody($target->maxBodyBytes()),
                $this->request->getMethod()
            );
            $registrations = $this->registrations();
            $context = $registrations->context($target, $this->queryText(HookUrl::WEBHOOK));
            $reply = $this->handshakes($registrations)->answer($target, $request, $context);
            if ($reply !== null) {
                return $this->handshakeResponse($reply);
            }
            $result = $this->intake()->accept($target, $request, $context);
        } catch (WebhookRefused $e) {
            $this->logRefusal($connectionId, $e->reason());
            throw new \Gaia\Exception\UnAuthorized(self::REFUSED);
        } catch (WebhookUnreadable $e) {
            throw new \Gaia\Exception\BadRequest($e->getMessage());
        }

        $this->response->setStatusCode(202, 'Accepted');
        return $this->returnResponse(['meta' => $this->acceptedMeta($result)]);
    }

    /**
     * An accepted delivery's `meta`: the counts of its events, and `status` for a delivery of one event (D-019).
     * @param WebhookIntakeResult $result
     * @return array
     */
    private function acceptedMeta(WebhookIntakeResult $result)
    {
        $meta = $result->status() === null ? [] : ['status' => $result->status()];

        return $meta + [
            WebhookIntake::STORED => $result->stored(),
            WebhookIntake::DUPLICATE => $result->duplicate(),
            WebhookIntake::IGNORED => $result->ignored(),
        ];
    }

    /**
     * A connector's handshake reply, sent as it is.
     * @param HandshakeReply $reply
     * @return \Phalcon\Http\Response
     */
    private function handshakeResponse(HandshakeReply $reply)
    {
        $this->response->setStatusCode($reply->status());
        foreach ($reply->headers() as $name => $value) {
            $this->response->setHeader($name, $value);
        }
        $this->response->setContent($reply->body());

        return $this->response;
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
     * @return WebhookRegistrations
     */
    protected function registrations()
    {
        return new WebhookRegistrations($this->getDI()->getShared('db'));
    }

    /**
     * @param WebhookRegistrations $registrations
     * @return WebhookHandshakes
     */
    protected function handshakes(WebhookRegistrations $registrations)
    {
        return new WebhookHandshakes($registrations);
    }

    /**
     * @return WebhookIntake
     */
    protected function intake()
    {
        return new WebhookIntake();
    }
}
