<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\RegisteredWebhook;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The inbound half of the Asana connector (Integrations D-007, D-017, D-018, D-019, D-022). Asana webhooks are
 * registered through its API (AsanaConnector::registerWebhook); the scope is the project gid.
 *
 * - Handshake: Asana's registration call posts the callback URL with an `X-Hook-Secret` header, which must be echoed
 *   in the reply's header; the secret is returned for the endpoint to store on the pending registration.
 * - Verification: `X-Hook-Signature` is the hex HMAC-SHA256 of the raw body with that secret (the registration's
 *   handshake secret). A delivery that names no registration, or one with no secret, verifies nothing. Constant-time.
 * - Reading: a delivery is `{"events": [...]}` and has no id of its own, so each event is its own WebhookEvent with a
 *   delivery id that is the SHA-256 of the event's JSON (stable across redeliveries). Event types are
 *   `asana.<resource type>_<action>`; the declared ones are `asana.task_added`, `asana.task_changed` and
 *   `asana.story_added`. The remote record is the task, `asana.task`: the event's resource for a task, its parent for
 *   a story.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class AsanaWebhooks
{
    public const HEADER_SECRET = 'X-Hook-Secret';
    public const HEADER_SIGNATURE = 'X-Hook-Signature';

    public const EVENT_TASK_ADDED = 'asana.task_added';
    public const EVENT_TASK_CHANGED = 'asana.task_changed';
    public const EVENT_STORY_ADDED = 'asana.story_added';

    /**
     * The create_issue config a task event pre-fills (Integrations D-028): the task's name. The delivery does not carry
     * the task's notes, Asana has no priority, and the project and section are site-specific.
     */
    public const CREATE_ISSUE_TASK_DEFAULTS = [
        'subject' => '{event.resource.name}',
    ];

    /**
     * The create_issue config a story event pre-fills: the name of the task the story is on (the delivery's parent).
     */
    public const CREATE_ISSUE_STORY_DEFAULTS = [
        'subject' => '{event.parent.name}',
    ];

    public const REMOTE_TYPE_TASK = 'asana.task';

    /**
     * @return TriggerDescriptor[]
     */
    public function triggers(): array
    {
        $string = ['type' => 'string'];
        $resource = ['type' => 'object', 'properties' => ['gid' => $string, 'resource_type' => $string, 'resource_subtype' => $string, 'name' => $string], 'required' => ['gid', 'resource_type']];
        $payload = [
            'type' => 'object',
            'properties' => [
                'action' => $string,
                'created_at' => $string,
                'user' => ['type' => 'object', 'properties' => ['gid' => $string, 'resource_type' => $string, 'name' => $string]],
                'resource' => $resource,
                'parent' => ['type' => ['object', 'null'], 'properties' => ['gid' => $string, 'resource_type' => $string, 'name' => $string]],
                'change' => [
                    'type' => 'object',
                    'properties' => ['field' => $string, 'action' => $string, 'new_value' => ['type' => ['string', 'number', 'boolean', 'object', 'array', 'null']], 'added_value' => ['type' => ['string', 'number', 'boolean', 'object', 'array', 'null']], 'removed_value' => ['type' => ['string', 'number', 'boolean', 'object', 'array', 'null']]],
                ],
            ],
            'required' => ['action', 'resource'],
        ];

        $taskDefaults = ['create_issue' => self::CREATE_ISSUE_TASK_DEFAULTS];

        return [
            new TriggerDescriptor(self::EVENT_TASK_ADDED, $payload, $taskDefaults),
            new TriggerDescriptor(self::EVENT_TASK_CHANGED, $payload, $taskDefaults),
            new TriggerDescriptor(self::EVENT_STORY_ADDED, $payload, ['create_issue' => self::CREATE_ISSUE_STORY_DEFAULTS]),
        ];
    }

    /**
     * The reply to Asana's handshake request, or null for an ordinary delivery.
     *
     * @throws ConnectorError When the secret is not a usable header value
     */
    public function handshake(WebhookRequest $request): ?HandshakeReply
    {
        $secret = $request->header(self::HEADER_SECRET);
        if ($secret === null) {
            return null;
        }
        $secret = trim($secret);
        if ($secret === '' || strlen($secret) > HandshakeReply::MAX_SECRET || preg_match('/[\x00-\x1F\x7F]/', $secret) === 1) {
            throw ConnectorError::nonRetryable('The Asana handshake secret is not usable.');
        }

        return new HandshakeReply(200, [self::HEADER_SECRET => $secret], '', $secret);
    }

    /**
     * Whether the delivery carries the signature of its body made with the registration's handshake secret.
     */
    public function verify(WebhookRequest $request, ?RegisteredWebhook $registration): bool
    {
        $secret = $registration === null ? null : $registration->handshakeSecret();
        $signature = $request->header(self::HEADER_SIGNATURE);
        if ($secret === null || $secret === '' || $signature === null || trim($signature) === '') {
            return false;
        }

        return hash_equals(self::signature($request->body(), $secret), trim($signature));
    }

    /**
     * Every event of a verified delivery, in order; an empty list for Asana's heartbeat.
     *
     * @return WebhookEvent[]
     * @throws ConnectorError When the body is not a JSON object with an `events` list of objects
     */
    public function parseBatch(WebhookRequest $request): array
    {
        $payload = json_decode($request->body(), true);
        if (!is_array($payload) || !isset($payload['events']) || !is_array($payload['events']) || !self::isList($payload['events'])) {
            throw ConnectorError::nonRetryable('An Asana delivery needs a JSON object body with an events list.');
        }
        $events = [];
        foreach ($payload['events'] as $event) {
            $events[] = $this->event($event);
        }

        return $events;
    }

    /**
     * The `X-Hook-Signature` value for a body and the webhook's secret.
     */
    public static function signature(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /**
     * @param mixed $event
     * @throws ConnectorError
     */
    private function event($event): WebhookEvent
    {
        $type = is_array($event) && is_array($event['resource'] ?? null) ? ($event['resource']['resource_type'] ?? null) : null;
        $action = is_array($event) ? ($event['action'] ?? null) : null;
        if (!is_string($type) || trim($type) === '' || !is_string($action) || trim($action) === '') {
            // One malformed event must not lose the rest of a verified delivery: the caller drops undeclared types.
            return new WebhookEvent(hash('sha256', (string) json_encode($event)), 'asana.unknown', is_array($event) ? $event : [], null, null);
        }

        $taskGid = null;
        if ($type === 'task') {
            $taskGid = $event['resource']['gid'] ?? null;
        } elseif ($type === 'story' && is_array($event['parent'] ?? null) && ($event['parent']['resource_type'] ?? null) === 'task') {
            $taskGid = $event['parent']['gid'] ?? null;
        }
        $hasTask = is_string($taskGid) && $taskGid !== '' && trim($taskGid) === $taskGid && strlen($taskGid) <= WebhookEvent::MAX_REMOTE_ID;

        return new WebhookEvent(
            hash('sha256', (string) json_encode($event)),
            self::eventType($type, $action),
            $event,
            $hasTask ? self::REMOTE_TYPE_TASK : null,
            $hasTask ? $taskGid : null
        );
    }

    /**
     * asana.<resource type>_<action>, lower snake case; undeclared ones are dropped by the caller.
     */
    private static function eventType(string $type, string $action): string
    {
        $name = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', "{$type}_{$action}"));
        $name = trim(substr($name, 0, 80), '_');

        return 'asana.' . ($name === '' || !ctype_alpha($name[0]) ? 'unknown' : $name);
    }

    private static function isList(array $values): bool
    {
        return $values === [] || array_keys($values) === range(0, count($values) - 1);
    }
}
