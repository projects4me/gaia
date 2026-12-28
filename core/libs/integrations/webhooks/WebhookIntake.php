<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\IntegrationLog;
use Gaia\Libraries\Integrations\ParsesWebhookBatches;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Di\Di;

/**
 * Takes in one webhook delivery for a target WebhookTargets found (Integrations D-007, PP-009): the connector
 * verifies the signature (else WebhookRefused) and parses the event, or each event of a batch from a connector that
 * implements ParsesWebhookBatches (D-019), else WebhookUnreadable. Each event of a declared type is stored in the inbox
 * on its own row (`stored`, or `duplicate` for a delivery id the connection already has); an undeclared one is logged
 * and dropped (`ignored`). The WebhookIntakeResult counts them.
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

    /**
     * The most events one delivery may hold (Integrations D-019): a bigger batch is unreadable, so one request never
     * makes an unbounded number of inserts.
     */
    public const MAX_BATCH_EVENTS = 500;

    /**
     * The integration.webhook line's result for each event status.
     */
    private const LOG_RESULTS = [
        self::STORED => IntegrationLog::VERIFIED,
        self::DUPLICATE => IntegrationLog::DUPLICATE,
        self::IGNORED => IntegrationLog::DROPPED,
    ];

    private ?ConnectorRegistry $registry;
    private ?WebhookInbox $inbox;
    private ?IntegrationLog $log;

    /**
     * @param ConnectorRegistry|null $registry The DI's connectorRegistry when null
     * @param WebhookInbox|null $inbox On the app's database when null
     * @param IntegrationLog|null $log Writes the integration.webhook line
     */
    public function __construct(?ConnectorRegistry $registry = null, ?WebhookInbox $inbox = null, ?IntegrationLog $log = null)
    {
        $this->log = $log ?? new IntegrationLog();
        $this->registry = $registry;
        $this->inbox = $inbox;
    }

    /**
     * Verify, parse and store (or drop) a delivery for its target.
     * @param WebhookTarget $target
     * @param WebhookRequest $request
     * @param WebhookContext|null $context What the connector verifies against; the target's connection alone when null
     * @return WebhookIntakeResult How many events were stored, duplicate and ignored
     * @throws WebhookRefused When the connector does not verify the delivery
     * @throws WebhookUnreadable When a verified delivery cannot be parsed
     */
    public function accept(WebhookTarget $target, WebhookRequest $request, ?WebhookContext $context = null): WebhookIntakeResult
    {
        $connector = $target->connector();
        try {
            $verified = $connector->verifyWebhook($request, $context ?? new WebhookContext($target->connection()));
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
            $this->logDelivery($target, null, IntegrationLog::REJECTED);
            throw new WebhookRefused(WebhookRefused::BAD_SIGNATURE);
        }
        $batch = $connector instanceof ParsesWebhookBatches;
        $events = $this->events($target, $request);
        $result = new WebhookIntakeResult($batch);
        if ($events === []) {
            // A batch with no events (Asana's heartbeat): verified, nothing to store.
            $this->logDelivery($target, null, IntegrationLog::VERIFIED);
            return $result;
        }

        $declared = [];
        $outcomes = [];
        foreach ($events as $index => $event) {
            if ($this->registry()->trigger($target->connectorKey(), $target->connectorVersion(), $event->eventType()) === null) {
                $this->log('webhook event type not declared, dropped', [
                    'connectionId' => $target->connectionId(),
                    'connector' => $target->connectorKey() . '@' . $target->connectorVersion(),
                    'eventType' => $event->eventType(),
                    'deliveryId' => $event->deliveryId(),
                ]);
                $outcomes[$index] = self::IGNORED;
            } else {
                $declared[$index] = $event;
            }
        }
        $stored = $declared === [] ? [] : $this->inbox()->recordEach($target->connectionId(), $target->workspaceId(), array_values($declared));
        foreach (array_keys($declared) as $position => $index) {
            $outcomes[$index] = $stored[$position] ? self::STORED : self::DUPLICATE;
        }
        ksort($outcomes);

        foreach ($outcomes as $index => $outcome) {
            $result->add($outcome);
            $this->logDelivery($target, $events[$index]->eventType(), self::LOG_RESULTS[$outcome]);
        }

        return $result;
    }

    /**
     * The delivery's events, each checked against the inbox's columns: one from Connector::parseWebhook, or the list
     * a ParsesWebhookBatches connector reads (Integrations D-019). Any event that cannot be read makes the whole
     * delivery unreadable, so nothing of it is stored.
     * @param WebhookTarget $target
     * @param WebhookRequest $request
     * @return WebhookEvent[]
     * @throws WebhookUnreadable
     */
    private function events(WebhookTarget $target, WebhookRequest $request): array
    {
        $connector = $target->connector();
        try {
            $events = $connector instanceof ParsesWebhookBatches
                ? $connector->parseWebhookBatch($request, $target->connection())
                : [$connector->parseWebhook($request, $target->connection())];
        } catch (ConnectorError | \InvalidArgumentException $e) {
            $this->logDelivery($target, null, IntegrationLog::REJECTED);
            throw new WebhookUnreadable($e->getMessage());
        }
        if (count($events) > self::MAX_BATCH_EVENTS) {
            $this->logDelivery($target, null, IntegrationLog::REJECTED);
            throw new WebhookUnreadable('The delivery holds more than ' . self::MAX_BATCH_EVENTS . ' events.');
        }
        foreach ($events as $event) {
            if (!$event instanceof WebhookEvent) {
                // A connector bug: the delivery is refused as unreadable, and the operator learns why.
                $this->log('webhook batch holds something other than an event', [
                    'connectionId' => $target->connectionId(),
                    'connector' => $target->connectorKey() . '@' . $target->connectorVersion(),
                ]);
                $this->logDelivery($target, null, IntegrationLog::REJECTED);
                throw new WebhookUnreadable('The delivery could not be read.');
            }
            if (mb_strlen($event->deliveryId()) > WebhookInbox::MAX_DELIVERY_ID || mb_strlen($event->eventType()) > WebhookInbox::MAX_EVENT_TYPE) {
                $this->logDelivery($target, null, IntegrationLog::REJECTED);
                throw new WebhookUnreadable('The delivery id or event type is too long.');
            }
        }

        return array_values($events);
    }

    /**
     * @param WebhookTarget $target
     * @param string|null $eventType
     * @param string $result
     * @return void
     */
    private function logDelivery(WebhookTarget $target, ?string $eventType, string $result): void
    {
        $this->log->webhook($target->connectorKey(), $target->connectionId(), $eventType, $result);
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
