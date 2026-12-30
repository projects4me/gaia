<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Trello;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\RegisteredWebhook;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The inbound half of the Trello connector (Integrations D-007, D-017, D-018, D-021): the events it accepts, the
 * signature check and reading a delivery. Trello webhooks are registered through its API by the connector
 * (TrelloConnector::registerWebhook); the scope is the board id.
 *
 * - Verification: Trello signs the raw body followed by the callback URL it was registered with: header
 *   `X-Trello-Webhook` is base64(HMAC-SHA1(app secret, body . callbackURL)). The connection keeps the app secret as
 *   `appSecret`; the callback URL is the registration's, so a delivery that names no registration verifies nothing,
 *   and neither does a connection without the secret. The check is constant-time.
 * - Reading: the delivery id is the action's id (`action.id`), the event type comes from `action.type`
 *   (`createCard` is `trello.card_created`, `updateCard` is `trello.card_updated`, `commentCard` is
 *   `trello.card_commented`) and the payload is the JSON body.
 * - The remote record: the card in `action.data.card.id`, as the remote type `trello.card` (D-015).
 * - Declared types are those three; any other action type is dropped. Trello's HEAD check of the URL is answered by
 *   the endpoint (D-018), not here.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Trello
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TrelloWebhooks
{
    public const HEADER_SIGNATURE = 'X-Trello-Webhook';

    public const EVENT_CARD_CREATED = 'trello.card_created';
    public const EVENT_CARD_UPDATED = 'trello.card_updated';
    public const EVENT_CARD_COMMENTED = 'trello.card_commented';

    /**
     * The create_issue config a card event pre-fills (Integrations D-028): the card's name and description. Trello has
     * no priority, and the board and list are site-specific.
     */
    public const CREATE_ISSUE_CARD_DEFAULTS = [
        'subject' => '{event.action.data.card.name}',
        'description' => '{event.action.data.card.desc}',
    ];

    /**
     * The create_issue config a comment event pre-fills: the card's name and the comment's text.
     */
    public const CREATE_ISSUE_COMMENT_DEFAULTS = [
        'subject' => '{event.action.data.card.name}',
        'description' => '{event.action.data.text}',
    ];

    public const REMOTE_TYPE_CARD = 'trello.card';

    private const ACTION_EVENTS = [
        'createCard' => self::EVENT_CARD_CREATED,
        'updateCard' => self::EVENT_CARD_UPDATED,
        'commentCard' => self::EVENT_CARD_COMMENTED,
    ];

    /**
     * @return TriggerDescriptor[]
     */
    public function triggers(): array
    {
        $string = ['type' => 'string'];
        $named = ['type' => 'object', 'properties' => ['id' => $string, 'name' => $string]];
        $card = [
            'type' => 'object',
            'properties' => [
                'id' => $string,
                'name' => $string,
                'desc' => $string,
                'idShort' => ['type' => 'integer'],
                'shortLink' => $string,
                'due' => ['type' => ['string', 'null']],
                'dueComplete' => ['type' => 'boolean'],
                'closed' => ['type' => 'boolean'],
                'idList' => $string,
            ],
            'required' => ['id'],
        ];
        $data = [
            'type' => 'object',
            'properties' => [
                'card' => $card,
                'list' => $named,
                'listBefore' => $named,
                'listAfter' => $named,
                'board' => ['type' => 'object', 'properties' => ['id' => $string, 'name' => $string, 'shortLink' => $string]],
                'old' => ['type' => 'object', 'properties' => $card['properties']],
                'text' => $string,
            ],
            'required' => ['card'],
        ];
        $payload = [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => $string,
                        'type' => $string,
                        'date' => $string,
                        'idMemberCreator' => $string,
                        'memberCreator' => [
                            'type' => 'object',
                            'properties' => ['id' => $string, 'username' => $string, 'fullName' => $string],
                        ],
                        'data' => $data,
                    ],
                    'required' => ['id', 'type', 'data'],
                ],
                'model' => ['type' => 'object', 'properties' => ['id' => $string, 'name' => $string, 'url' => $string]],
            ],
            'required' => ['action'],
        ];

        $cardDefaults = ['create_issue' => self::CREATE_ISSUE_CARD_DEFAULTS];

        return [
            new TriggerDescriptor(self::EVENT_CARD_CREATED, $payload, $cardDefaults),
            new TriggerDescriptor(self::EVENT_CARD_UPDATED, $payload, $cardDefaults),
            new TriggerDescriptor(self::EVENT_CARD_COMMENTED, $payload, ['create_issue' => self::CREATE_ISSUE_COMMENT_DEFAULTS]),
        ];
    }

    /**
     * Whether the delivery carries the signature of its body and the registration's callback URL made with the
     * connection's app secret.
     *
     * @param WebhookRequest $request
     * @param ConnectorConnection $connection
     * @param RegisteredWebhook|null $registration The webhook the delivery is for
     * @return bool
     */
    public function verify(WebhookRequest $request, ConnectorConnection $connection, ?RegisteredWebhook $registration): bool
    {
        $secret = $connection->secret(TrelloConnector::FIELD_APP_SECRET);
        $signature = $request->header(self::HEADER_SIGNATURE);
        if ($registration === null || $secret === null || $secret === '' || $signature === null || trim($signature) === '') {
            return false;
        }

        return hash_equals(self::signature($request->body(), $registration->callbackUrl(), $secret), trim($signature));
    }

    /**
     * The event a verified delivery carries.
     *
     * @param WebhookRequest $request
     * @return WebhookEvent
     * @throws ConnectorError When the body is not a JSON object with an action that has an id and a type
     */
    public function parse(WebhookRequest $request): WebhookEvent
    {
        $payload = json_decode($request->body(), true);
        $action = is_array($payload) && is_array($payload['action'] ?? null) ? $payload['action'] : null;
        $id = is_array($action) && is_string($action['id'] ?? null) ? trim($action['id']) : '';
        $type = is_array($action) && is_string($action['type'] ?? null) ? trim($action['type']) : '';
        if ($id === '' || $type === '') {
            throw ConnectorError::nonRetryable('A Trello delivery needs a JSON object body with an action that has an id and a type.');
        }

        $cardId = $action['data']['card']['id'] ?? null;
        $hasCard = is_string($cardId) && $cardId !== '' && trim($cardId) === $cardId && strlen($cardId) <= WebhookEvent::MAX_REMOTE_ID;

        return new WebhookEvent(
            $id,
            self::eventType($type),
            $payload,
            $hasCard ? self::REMOTE_TYPE_CARD : null,
            $hasCard ? $cardId : null
        );
    }

    /**
     * The `X-Trello-Webhook` value Trello sends for a body and the callback URL of the webhook.
     */
    public static function signature(string $body, string $callbackUrl, string $secret): string
    {
        return base64_encode(hash_hmac('sha1', $body . $callbackUrl, $secret, true));
    }

    /**
     * An action type as an event type: the three declared ones by name, any other as trello.<lower_snake_case> (which
     * is not declared, so it is dropped).
     */
    private static function eventType(string $actionType): string
    {
        if (isset(self::ACTION_EVENTS[$actionType])) {
            return self::ACTION_EVENTS[$actionType];
        }
        $snake = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $actionType)));
        $snake = trim(substr($snake, 0, 80), '_');

        return 'trello.' . ($snake === '' || !ctype_alpha($snake[0]) ? 'unknown' : $snake);
    }
}
