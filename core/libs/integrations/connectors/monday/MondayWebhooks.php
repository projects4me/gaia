<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The inbound half of the monday.com connector (Integrations D-007, D-017, D-018, D-023). Board webhooks are registered
 * through the GraphQL API, one per event (MondayConnector::registerWebhook); the scope is the board id.
 *
 * - Handshake: when a webhook is created, monday.com posts `{"challenge": "<token>"}` to the callback URL and expects
 *   the same JSON back. Nothing is stored (no secret).
 * - Verification: monday.com board webhooks are NOT signed (only the JWT-signed webhooks of monday apps are, which
 *   are out of scope). The only proof a delivery is ours is the per-connection hook secret in the callback URL, which
 *   the endpoint has already checked (D-007) before the connector is asked, so verify() accepts what reaches it. This
 *   is the one exception to PP-014 (verify every delivery with the remote's own signature); a leaked hook URL lets
 *   anyone post events for that connection until the admin resets the secret.
 * - Default mappings (D-028): an item event (create_pulse, update_column_value, change_status_column_value) pre-fills a
 *   create_issue step's subject with the item's name; board, group and column values get no default.
 * - Reading: a delivery is `{"event": {...}}`; the delivery id is `event.triggerUuid`, the event type is
 *   `monday.<event.type>` (declared: create_pulse, update_column_value, change_status_column_value, create_update)
 *   and the remote record is the item, `monday.item`, by `event.pulseId`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class MondayWebhooks
{
    public const EVENT_CREATE_PULSE = 'monday.create_pulse';
    public const EVENT_UPDATE_COLUMN_VALUE = 'monday.update_column_value';
    public const EVENT_CHANGE_STATUS = 'monday.change_status_column_value';
    public const EVENT_CREATE_UPDATE = 'monday.create_update';

    public const REMOTE_TYPE_ITEM = 'monday.item';

    /**
     * The monday.com event names a webhook is created for, which are the declared triggers without their prefix.
     */
    public const SUBSCRIBED = ['create_pulse', 'update_column_value', 'change_status_column_value', 'create_update'];

    /**
     * The create_issue config an item event pre-fills (Integrations D-028).
     */
    public const CREATE_ISSUE_DEFAULTS = ['subject' => '{event.pulseName}'];

    private const MAX_CHALLENGE = 2000;

    /**
     * @return TriggerDescriptor[]
     */
    public function triggers(): array
    {
        $string = ['type' => 'string'];
        $base = [
            'userId' => ['type' => ['integer', 'string']],
            'boardId' => ['type' => ['integer', 'string']],
            'pulseId' => ['type' => ['integer', 'string']],
            'pulseName' => $string,
            'groupId' => $string,
            'groupName' => $string,
            'groupColor' => $string,
            'isTopGroup' => ['type' => 'boolean'],
            'app' => $string,
            'type' => $string,
            'triggerTime' => $string,
            'triggerUuid' => $string,
            'subscriptionId' => ['type' => ['integer', 'string']],
        ];
        $wrap = function (array $extra) use ($base) {
            return [
                'type' => 'object',
                'properties' => ['event' => ['type' => 'object', 'properties' => $base + $extra, 'required' => ['type', 'triggerUuid']]],
                'required' => ['event'],
            ];
        };
        $column = ['columnId' => $string, 'columnType' => $string, 'columnTitle' => $string, 'value' => ['type' => ['object', 'array', 'null']], 'previousValue' => ['type' => ['object', 'array', 'null']], 'changedAt' => ['type' => 'number']];

        $itemDefaults = ['create_issue' => self::CREATE_ISSUE_DEFAULTS];

        return [
            new TriggerDescriptor(self::EVENT_CREATE_PULSE, $wrap(['columnValues' => ['type' => 'object']]), $itemDefaults),
            new TriggerDescriptor(self::EVENT_UPDATE_COLUMN_VALUE, $wrap($column), $itemDefaults),
            new TriggerDescriptor(self::EVENT_CHANGE_STATUS, $wrap($column), $itemDefaults),
            new TriggerDescriptor(self::EVENT_CREATE_UPDATE, $wrap(['updateId' => ['type' => ['integer', 'string']], 'body' => $string, 'textBody' => $string, 'replyId' => ['type' => ['integer', 'string', 'null']]])),
        ];
    }

    /**
     * The reply to monday.com's challenge, or null for an ordinary delivery.
     *
     * @throws ConnectorError When the challenge is not usable
     */
    public function handshake(WebhookRequest $request): ?HandshakeReply
    {
        $payload = json_decode($request->body(), true);
        if (!is_array($payload) || !array_key_exists('challenge', $payload)) {
            return null;
        }
        $challenge = $payload['challenge'];
        if (!is_string($challenge) || $challenge === '' || strlen($challenge) > self::MAX_CHALLENGE) {
            throw ConnectorError::nonRetryable('The monday.com challenge is not usable.');
        }

        return new HandshakeReply(200, ['Content-Type' => 'application/json'], (string) json_encode(['challenge' => $challenge]));
    }

    /**
     * monday.com board webhooks carry no signature: a delivery that reached the connector has passed the hook secret
     * of the URL (D-007), which is all there is to check.
     */
    public function verify(WebhookRequest $request): bool
    {
        return true;
    }

    /**
     * The event of a delivery.
     *
     * @throws ConnectorError When the body is not a JSON object with an `event` that has a type and a triggerUuid
     */
    public function parse(WebhookRequest $request): WebhookEvent
    {
        $payload = json_decode($request->body(), true);
        $event = is_array($payload) && is_array($payload['event'] ?? null) ? $payload['event'] : null;
        $type = $event['type'] ?? null;
        $uuid = $event['triggerUuid'] ?? null;
        if (!is_string($type) || trim($type) === '' || !is_string($uuid) || trim($uuid) === '') {
            throw ConnectorError::nonRetryable('A monday.com delivery needs a JSON object body with an event that has a type and a triggerUuid.');
        }
        $pulse = $event['pulseId'] ?? null;
        $pulse = is_int($pulse) ? (string) $pulse : $pulse;
        $hasItem = is_string($pulse) && $pulse !== '' && trim($pulse) === $pulse && strlen($pulse) <= WebhookEvent::MAX_REMOTE_ID;

        return new WebhookEvent(
            $uuid,
            self::eventType($type),
            $payload,
            $hasItem ? self::REMOTE_TYPE_ITEM : null,
            $hasItem ? $pulse : null
        );
    }

    /**
     * monday.<type>, lower snake case; undeclared ones are dropped by the caller.
     */
    private static function eventType(string $type): string
    {
        $name = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $type));
        $name = trim(substr($name, 0, 80), '_');

        return 'monday.' . ($name === '' || !ctype_alpha($name[0]) ? 'unknown' : $name);
    }
}
