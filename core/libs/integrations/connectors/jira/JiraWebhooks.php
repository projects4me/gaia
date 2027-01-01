<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\InputFieldOptions;
use Gaia\Libraries\Integrations\PayloadFieldOptions;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The inbound half of the Jira connector (Integrations D-007, D-020): the event types it accepts, the signature check
 * and reading a delivery. A site admin registers the webhook in Jira's admin UI (the connector does not register one).
 *
 * - Verification: a Jira admin webhook with a secret signs the raw body with it (HMAC-SHA256, header
 *   `X-Hub-Signature: sha256=<hex>`); the connection keeps that secret as `webhookSecret`. The check is constant-time,
 *   and a connection without the secret verifies nothing.
 * - Reading: the delivery id is `X-Atlassian-Webhook-Identifier`; the event type is the body's `webhookEvent`, with the
 *   `jira:` colon made a dot, since an event type is lower-case words and dots (`jira:issue_created` is
 *   `jira.issue_created`; `comment_created` is `jira.comment_created`). The payload is the JSON body.
 * - The remote record: the delivery's `issue.id`, as the remote type `jira.issue`, so the run gets the linked Gaia
 *   record (D-015).
 * - Declared types: `jira.issue_created`, `jira.issue_updated` and `jira.comment_created`; any other is dropped.
 * - Default mappings (D-028): an issue event pre-fills a create_issue step with the issue's summary, description and
 *   priority (Jira's priority names mapped to Gaia's with valueMap, medium otherwise). The project, issue type and
 *   people are site-specific and get no default.
 * - Choices (D-030): the issue events' issuetype.name, priority.name and project.key take their values from the
 *   choices of create_issue's issueType, priority and project, and status.name from transition_issue's status.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class JiraWebhooks
{
    public const HEADER_SIGNATURE = 'X-Hub-Signature';
    public const HEADER_DELIVERY = 'X-Atlassian-Webhook-Identifier';

    public const EVENT_ISSUE_CREATED = 'jira.issue_created';
    public const EVENT_ISSUE_UPDATED = 'jira.issue_updated';
    public const EVENT_COMMENT_CREATED = 'jira.comment_created';

    public const REMOTE_TYPE_ISSUE = 'jira.issue';

    /**
     * Jira's priority names, by the Gaia priority each becomes.
     */
    public const PRIORITY_TO_GAIA = ['Highest' => 'critical', 'High' => 'high', 'Medium' => 'medium', 'Low' => 'low', 'Lowest' => 'low'];

    /**
     * The create_issue config an issue event pre-fills (Integrations D-028).
     */
    public const CREATE_ISSUE_DEFAULTS = [
        'subject' => '{event.issue.fields.summary}',
        'description' => '{event.issue.fields.description}',
        'priority' => ['expr' => ['valueMap' => [['field' => 'event.issue.fields.priority.name'], self::PRIORITY_TO_GAIA, 'medium']]],
    ];

    /**
     * @return TriggerDescriptor[]
     */
    public function triggers(): array
    {
        $string = ['type' => 'string'];
        $nullableString = ['type' => ['string', 'null']];
        // Jira sends a text field as wiki markup (a string) or as Atlassian Document Format (an object), or null;
        // parse() flattens the object to text, so the trigger offers it as text.
        $richText = ['type' => ['string', 'null']];
        // A marked field's values are one of the choices of an operation input (Integrations D-030).
        $choices = function (string $operation, string $field) use ($string): array {
            return $string + [InputFieldOptions::MARKER => [PayloadFieldOptions::OPERATION => $operation, PayloadFieldOptions::FIELD => $field]];
        };
        $named = function (string $title, array $name) use ($string): array {
            return [
                'type' => ['object', 'null'],
                'title' => $title,
                'properties' => ['id' => $string, 'name' => $name],
            ];
        };
        $person = function (string $title) use ($string, $nullableString): array {
            return [
                'type' => ['object', 'null'],
                'title' => $title,
                'properties' => [
                    'accountId' => $string,
                    'displayName' => $string,
                    'emailAddress' => $nullableString,
                ],
            ];
        };
        $issue = [
            'type' => 'object',
            'title' => 'Issue',
            'properties' => [
                'id' => $string,
                'key' => $string,
                'fields' => [
                    'type' => 'object',
                    'properties' => [
                        'summary' => ['type' => 'string', 'title' => 'Summary'],
                        'description' => ['title' => 'Description'] + $richText,
                        'environment' => ['title' => 'Environment'] + $richText,
                        'issuetype' => $named('Issue type', $choices(JiraConnector::OP_CREATE_ISSUE, 'issueType')),
                        'priority' => $named('Priority', $choices(JiraConnector::OP_CREATE_ISSUE, 'priority')),
                        'status' => $named('Status', $choices(JiraConnector::OP_TRANSITION_ISSUE, 'status')),
                        'labels' => ['type' => 'array', 'title' => 'Labels', 'items' => $string],
                        'project' => [
                            'type' => 'object',
                            'title' => 'Project',
                            'properties' => ['id' => $string, 'key' => $choices(JiraConnector::OP_CREATE_ISSUE, 'project'), 'name' => $string],
                        ],
                        'assignee' => $person('Assignee'),
                        'reporter' => $person('Reporter'),
                        'created' => ['type' => 'string', 'title' => 'Created'],
                        'updated' => ['type' => 'string', 'title' => 'Updated'],
                        'duedate' => ['type' => ['string', 'null'], 'title' => 'Due date'],
                    ],
                ],
            ],
            'required' => ['id', 'key'],
        ];
        $user = $person('Changed by');
        $issueEvent = [
            'type' => 'object',
            'properties' => ['webhookEvent' => $string, 'timestamp' => ['type' => 'integer'], 'user' => $user, 'issue' => $issue],
            'required' => ['webhookEvent', 'issue'],
        ];

        $issueDefaults = ['create_issue' => self::CREATE_ISSUE_DEFAULTS];

        return [
            new TriggerDescriptor(self::EVENT_ISSUE_CREATED, $issueEvent, $issueDefaults),
            new TriggerDescriptor(self::EVENT_ISSUE_UPDATED, $issueEvent, $issueDefaults),
            new TriggerDescriptor(self::EVENT_COMMENT_CREATED, [
                'type' => 'object',
                'properties' => [
                    'webhookEvent' => $string,
                    'timestamp' => ['type' => 'integer'],
                    'user' => $user,
                    'issue' => $issue,
                    'comment' => [
                        'type' => 'object',
                        'title' => 'Comment',
                        'properties' => [
                            'id' => $string,
                            'body' => ['title' => 'Body'] + $richText,
                            'author' => $person('Comment author'),
                            'created' => ['type' => 'string', 'title' => 'Created'],
                        ],
                    ],
                ],
                'required' => ['webhookEvent', 'issue', 'comment'],
            ]),
        ];
    }

    /**
     * Whether the delivery carries the signature of its body made with the connection's webhook secret.
     *
     * @param WebhookRequest $request
     * @param ConnectorConnection $connection
     * @return bool
     */
    public function verify(WebhookRequest $request, ConnectorConnection $connection): bool
    {
        $secret = $connection->secret(JiraConnector::FIELD_WEBHOOK_SECRET);
        $signature = $request->header(self::HEADER_SIGNATURE);
        if ($secret === null || $secret === '' || $signature === null || $signature === '') {
            return false;
        }

        return hash_equals(self::signature($request->body(), $secret), strtolower(trim($signature)));
    }

    /**
     * The event a verified delivery carries.
     *
     * @param WebhookRequest $request
     * @return WebhookEvent
     * @throws ConnectorError When the delivery id, the webhookEvent or a JSON object body is missing
     */
    public function parse(WebhookRequest $request): WebhookEvent
    {
        $delivery = trim((string) $request->header(self::HEADER_DELIVERY));
        // An empty array is an object only when the body starts with a brace; a list is never an object.
        $payload = json_decode($request->body(), true);
        $payload = is_array($payload) && ($payload === [] ? str_starts_with(ltrim($request->body()), '{') : !array_is_list($payload)) ? $payload : null;
        $name = is_array($payload) && is_string($payload['webhookEvent'] ?? null) ? trim($payload['webhookEvent']) : '';
        if ($delivery === '' || $name === '') {
            throw ConnectorError::nonRetryable('A Jira delivery needs X-Atlassian-Webhook-Identifier and a JSON object body with a webhookEvent.');
        }

        $issueId = $payload['issue']['id'] ?? null;
        $issueId = is_int($issueId) ? (string) $issueId : $issueId;
        $hasIssue = is_string($issueId) && trim($issueId) !== '' && trim($issueId) === $issueId && strlen($issueId) <= WebhookEvent::MAX_REMOTE_ID;

        return new WebhookEvent(
            $delivery,
            self::eventType($name),
            self::flattenRichText($payload),
            $hasIssue ? self::REMOTE_TYPE_ISSUE : null,
            $hasIssue ? $issueId : null
        );
    }

    /**
     * The payload with each ADF object in a known rich-text field (issue description and environment, comment body)
     * replaced by its plain text; a string or null stays as it is.
     *
     * @param array $payload
     * @return array
     */
    private static function flattenRichText(array $payload): array
    {
        foreach ([['issue', 'fields', 'description'], ['issue', 'fields', 'environment'], ['comment', 'body']] as $path) {
            $parent = &$payload;
            foreach (array_slice($path, 0, -1) as $key) {
                if (!isset($parent[$key]) || !is_array($parent[$key])) {
                    continue 2;
                }
                $parent = &$parent[$key];
            }
            $leaf = end($path);
            if (isset($parent[$leaf]) && is_array($parent[$leaf])) {
                $parent[$leaf] = JiraAdf::toText($parent[$leaf]);
            }
            unset($parent);
        }

        return $payload;
    }

    /**
     * The `X-Hub-Signature` value Jira sends for a body.
     *
     * @param string $body
     * @param string $secret
     * @return string
     */
    public static function signature(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /**
     * Jira's webhookEvent as an event type: lower-cased, the colon a dot, and the jira. prefix when it has none.
     */
    private static function eventType(string $webhookEvent): string
    {
        $type = strtolower(str_replace(':', '.', $webhookEvent));

        return str_starts_with($type, 'jira.') ? $type : 'jira.' . $type;
    }
}
