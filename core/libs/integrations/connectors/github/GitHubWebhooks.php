<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;

/**
 * The inbound half of the GitHub connector (Process Platform — Integration platform §12, Integrations D-007): the
 * event types it accepts, the signature check and reading a delivery.
 *
 * - Verification: GitHub signs the raw body with the webhook secret set on the App or repository webhook
 *   (HMAC-SHA256, header `X-Hub-Signature-256: sha256=<hex>`); the connection keeps that secret as `webhookSecret`.
 *   The check is constant-time, and a connection without the secret verifies nothing.
 * - Reading: the delivery id is `X-GitHub-Delivery`, the event type `X-GitHub-Event` and the payload the JSON body.
 * - Declared types: `deployment_status`, `release` and `push`. Any other type, `ping` included, is not declared, so
 *   the endpoint drops it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class GitHubWebhooks
{
    public const HEADER_SIGNATURE = 'X-Hub-Signature-256';
    public const HEADER_DELIVERY = 'X-GitHub-Delivery';
    public const HEADER_EVENT = 'X-GitHub-Event';

    public const EVENT_DEPLOYMENT_STATUS = 'deployment_status';
    public const EVENT_RELEASE = 'release';
    public const EVENT_PUSH = 'push';

    /**
     * The create_issue config a release event pre-fills (Integrations D-028): the tag as the subject (a release's name
     * may be empty) and the release notes. GitHub has no priority; deployment_status and push carry no title or body,
     * and the repository is site-specific.
     */
    public const CREATE_ISSUE_RELEASE_DEFAULTS = [
        'subject' => '{event.release.tag_name}',
        'description' => '{event.release.body}',
    ];

    /**
     * The event types GitHub deliveries are stored for, with the part of each payload a flow relies on.
     *
     * @return TriggerDescriptor[]
     */
    public function triggers(): array
    {
        $string = ['type' => 'string'];
        $id = ['type' => 'integer'];
        $bool = ['type' => 'boolean'];
        $user = [
            'type' => 'object',
            'properties' => ['id' => $id, 'login' => $string, 'html_url' => $string, 'type' => $string],
        ];
        $repository = [
            'type' => 'object',
            'properties' => ['id' => $id, 'name' => $string, 'full_name' => $string, 'html_url' => $string, 'private' => $bool],
        ];
        $commit = [
            'type' => 'object',
            'properties' => [
                'id' => $string,
                'message' => $string,
                'timestamp' => $string,
                'url' => $string,
                'author' => ['type' => 'object', 'properties' => ['name' => $string, 'email' => $string, 'username' => $string]],
            ],
        ];

        return [
            new TriggerDescriptor(self::EVENT_DEPLOYMENT_STATUS, [
                'type' => 'object',
                'properties' => [
                    'action' => $string,
                    'deployment_status' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => $id,
                            'state' => $string,
                            'environment' => $string,
                            'description' => ['type' => ['string', 'null']],
                            'target_url' => ['type' => ['string', 'null']],
                            'log_url' => ['type' => ['string', 'null']],
                            'created_at' => $string,
                            'creator' => $user,
                        ],
                        'required' => ['state'],
                    ],
                    'deployment' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => $id,
                            'ref' => $string,
                            'sha' => $string,
                            'task' => $string,
                            'environment' => $string,
                            'description' => ['type' => ['string', 'null']],
                            'created_at' => $string,
                            'creator' => $user,
                        ],
                        'required' => ['id'],
                    ],
                    'repository' => $repository,
                    'sender' => $user,
                ],
                'required' => ['deployment_status', 'deployment'],
            ]),
            new TriggerDescriptor(self::EVENT_RELEASE, [
                'type' => 'object',
                'properties' => [
                    'action' => $string,
                    'release' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => $id,
                            'tag_name' => $string,
                            'name' => ['type' => ['string', 'null']],
                            'body' => ['type' => ['string', 'null']],
                            'html_url' => $string,
                            'target_commitish' => $string,
                            'draft' => $bool,
                            'prerelease' => $bool,
                            'created_at' => $string,
                            'published_at' => ['type' => ['string', 'null']],
                            'author' => $user,
                        ],
                        'required' => ['id', 'tag_name'],
                    ],
                    'repository' => $repository,
                    'sender' => $user,
                ],
                'required' => ['action', 'release'],
            ], ['create_issue' => self::CREATE_ISSUE_RELEASE_DEFAULTS]),
            new TriggerDescriptor(self::EVENT_PUSH, [
                'type' => 'object',
                'properties' => [
                    'ref' => $string,
                    'before' => $string,
                    'after' => $string,
                    'created' => $bool,
                    'deleted' => $bool,
                    'forced' => $bool,
                    'compare' => $string,
                    'commits' => ['type' => 'array', 'items' => $commit],
                    'head_commit' => ['type' => ['object', 'null'], 'properties' => $commit['properties']],
                    'pusher' => ['type' => 'object', 'properties' => ['name' => $string, 'email' => $string]],
                    'repository' => $repository,
                    'sender' => $user,
                ],
                'required' => ['ref', 'after'],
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
        $secret = $connection->secret(GitHubConnector::FIELD_WEBHOOK_SECRET);
        $signature = $request->header(self::HEADER_SIGNATURE);
        if ($secret === null || $secret === '' || $signature === null || $signature === '') {
            return false;
        }

        return hash_equals(self::signature($request->body(), $secret), $signature);
    }

    /**
     * The event a verified delivery carries.
     *
     * @param WebhookRequest $request
     * @return WebhookEvent
     * @throws ConnectorError When the delivery id, the event type or a JSON object body is missing
     */
    public function parse(WebhookRequest $request): WebhookEvent
    {
        $delivery = trim((string) $request->header(self::HEADER_DELIVERY));
        $type = trim((string) $request->header(self::HEADER_EVENT));
        // Decoded as objects first, so a JSON list (even an empty one) is told apart from an object.
        $payload = json_decode($request->body(), false) instanceof \stdClass ? json_decode($request->body(), true) : null;
        if ($delivery === '' || $type === '' || !is_array($payload)) {
            throw ConnectorError::nonRetryable('A GitHub delivery needs X-GitHub-Delivery, X-GitHub-Event and a JSON object body.');
        }

        return new WebhookEvent($delivery, $type, $payload);
    }

    /**
     * The `X-Hub-Signature-256` value GitHub sends for a body.
     *
     * @param string $body
     * @param string $secret
     * @return string
     */
    public static function signature(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }
}
