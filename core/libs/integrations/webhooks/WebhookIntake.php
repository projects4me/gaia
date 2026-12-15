<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\WebhookRequest;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Di\Di;

/**
 * Takes in one webhook delivery for a target WebhookTargets found (Integrations D-007, PP-009): the connector
 * verifies the signature (else WebhookRefused) and parses the event (else WebhookUnreadable). A declared event type is
 * stored in the inbox (`stored`, or `duplicate` for a delivery id the connection already has); an undeclared one is
 * logged and dropped (`ignored`).
 *
 * Nothing else is written and nothing is called: mapping and flows run later, from the inbox.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookIntake
{
    public const STORED = 'stored';
    public const DUPLICATE = 'duplicate';
    public const IGNORED = 'ignored';

    private ?ConnectorRegistry $registry;
    private ?WebhookInbox $inbox;

    /**
     * @param ConnectorRegistry|null $registry The DI's connectorRegistry when null
     * @param WebhookInbox|null $inbox On the app's database when null
     */
    public function __construct(?ConnectorRegistry $registry = null, ?WebhookInbox $inbox = null)
    {
        $this->registry = $registry;
        $this->inbox = $inbox;
    }

    /**
     * Verify, parse and store (or drop) a delivery for its target.
     * @param WebhookTarget $target
     * @param WebhookRequest $request
     * @return string STORED, DUPLICATE or IGNORED
     * @throws WebhookRefused When the connector does not verify the delivery
     * @throws WebhookUnreadable When a verified delivery cannot be parsed
     */
    public function accept(WebhookTarget $target, WebhookRequest $request): string
    {
        $connector = $target->connector();
        try {
            $verified = $connector->verifyWebhook($request, $target->connection());
        } catch (ConnectorError | \InvalidArgumentException $e) {
            $verified = false;
        } catch (\TypeError $e) {
            // A connector bug: still refused, so a sender learns nothing, but logged for the operator.
            $this->log('webhook verification failed in the connector', [
                'connectionId' => $target->connectionId(),
                'connector' => $target->connectorKey() . '@' . $target->connectorVersion(),
                'error' => $e->getMessage(),
            ]);
            $verified = false;
        }
        if (!$verified) {
            throw new WebhookRefused(WebhookRefused::BAD_SIGNATURE);
        }
        try {
            $event = $connector->parseWebhook($request, $target->connection());
        } catch (ConnectorError | \InvalidArgumentException $e) {
            throw new WebhookUnreadable($e->getMessage());
        }
        if (mb_strlen($event->deliveryId()) > WebhookInbox::MAX_DELIVERY_ID || mb_strlen($event->eventType()) > WebhookInbox::MAX_EVENT_TYPE) {
            throw new WebhookUnreadable('The delivery id or event type is too long.');
        }
        if ($this->registry()->trigger($target->connectorKey(), $target->connectorVersion(), $event->eventType()) === null) {
            $this->log('webhook event type not declared, dropped', [
                'connectionId' => $target->connectionId(),
                'connector' => $target->connectorKey() . '@' . $target->connectorVersion(),
                'eventType' => $event->eventType(),
                'deliveryId' => $event->deliveryId(),
            ]);
            return self::IGNORED;
        }

        return $this->inbox()->record($target->connectionId(), $target->workspaceId(), $event) ? self::STORED : self::DUPLICATE;
    }

    /**
     * @param string $message
     * @param array $context
     * @return void
     */
    protected function log(string $message, array $context): void
    {
        global $logger;

        if ($logger) {
            $logger->info($message, $context);
        }
    }

    private function registry(): ConnectorRegistry
    {
        if ($this->registry === null) {
            $this->registry = Di::getDefault()->getShared(ConnectorRegistry::SERVICE);
        }

        return $this->registry;
    }

    private function inbox(): WebhookInbox
    {
        if ($this->inbox === null) {
            /** @var AdapterInterface $db */
            $db = Di::getDefault()->getShared('db');
            $this->inbox = new WebhookInbox($db);
        }

        return $this->inbox;
    }
}
