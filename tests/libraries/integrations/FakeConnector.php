<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\RequestPreview;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * A connector to an imaginary system, for tests of the integration platform (connections, the execute job, the
 * workflow node, webhooks). It makes no network calls; its behaviour is driven by its input:
 *
 * - `create_item` (external_write, idempotent, outcome already_exists): returns `{id: "item-<name>"}`; with
 *   `exists: true` it ends in already_exists with the same id; with `status: <4xx/5xx>` (and `retryAfter`) it fails as
 *   that HTTP response would (ConnectorError::fromHttpStatus with this connector's limits, where 409 is retryable).
 * - `get_item` (external_read, sample output `{id: "item-sample"}`): returns `{id, name}` from the input.
 * - either operation takes `sleepMs` milliseconds first when the input names it, as a slow remote would.
 * - preview(): `create_item` is `POST https://fake.example/items` with `{name}`, `get_item` is
 *   `GET https://fake.example/items/<id>`, both with `Authorization: Bearer <token secret>` masked; an unknown
 *   operation fails non-retryable. Previews are not recorded in calls().
 * - test(): the credentials are valid when the `token` secret is `valid-token`; the `scopes` config (comma separated)
 *   must hold `items:read` and `items:write`.
 * - Webhooks: signed with `X-Fake-Signature: sha256=<HMAC-SHA256 of the body with the webhookSecret secret>`, delivery
 *   id in `X-Fake-Delivery`, event type in `X-Fake-Event`, payload the JSON body. Declared types: item.created,
 *   item.deleted.
 *
 * Every execute() call is recorded in calls() with its idempotency key.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FakeConnector implements Connector
{
    public const KEY = 'fake';
    public const VERSION = '1';
    public const VALID_TOKEN = 'valid-token';
    public const SCOPES = ['items:read', 'items:write'];

    /**
     * The remote type the fake's link operations create and target (Integrations D-014).
     */
    public const RECORD = 'fake.record';

    /**
     * @var array[] Each call as [operation, input, idempotencyKey]
     */
    private array $calls = [];

    /**
     * {@inheritdoc}
     */
    public function describe(): ConnectorDescription
    {
        return new ConnectorDescription(static::KEY, 'Fake system', static::VERSION, ['api_token'], [
            new ConfigField('baseUrl', 'Base URL', 'url'),
            new ConfigField('scopes', 'Granted scopes', 'string', false),
            new ConfigField('token', 'API token', 'string', true, true),
            new ConfigField('webhookSecret', 'Webhook secret', 'string', false, true),
        ], self::SCOPES);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $item = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']];
        $record = [
            'type' => 'object',
            'properties' => [
                'remoteId' => ['type' => 'string'],
                'remoteKey' => ['type' => 'string'],
                'remoteUrl' => ['type' => 'string'],
            ],
            'required' => ['remoteId'],
        ];
        $target = [
            'type' => 'object',
            'properties' => ['remoteId' => ['type' => 'string'], 'title' => ['type' => 'string']],
        ];

        return [
            new OperationDescriptor(
                'create_item',
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                $item,
                SideEffectClass::EXTERNAL_WRITE,
                ['already_exists'],
                true
            ),
            new OperationDescriptor(
                'get_item',
                ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']],
                $item,
                SideEffectClass::EXTERNAL_READ,
                [],
                false,
                ['id' => 'item-sample']
            ),
            // Link roles (Integrations D-014): create_record creates a fake.record; update_record and comment_record
            // target one, and comment_record ends in not_linked when the Gaia record has no link.
            new OperationDescriptor(
                'create_record',
                ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title']],
                $record,
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                OperationLink::creates(self::RECORD)
            ),
            new OperationDescriptor(
                'update_record',
                $target,
                $record,
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                OperationLink::targets(self::RECORD)
            ),
            new OperationDescriptor(
                'comment_record',
                $target,
                ['type' => 'object'],
                SideEffectClass::EXTERNAL_WRITE,
                [OperationLink::NOT_LINKED],
                true,
                null,
                OperationLink::targets(self::RECORD)
            ),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function triggers(): array
    {
        $schema = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']];

        return [new TriggerDescriptor('item.created', $schema), new TriggerDescriptor('item.deleted', $schema)];
    }

    /**
     * {@inheritdoc}
     */
    public function limits(): ConnectorLimits
    {
        return new ConnectorLimits(2, 10, 2, [409]);
    }

    /**
     * {@inheritdoc}
     */
    public function test(ConnectorConnection $connection): ConnectionTestResult
    {
        if ($connection->secret('token') !== self::VALID_TOKEN) {
            return new ConnectionTestResult(false, [], 'The API token was refused.');
        }
        $granted = array_map('trim', explode(',', (string) $connection->config('scopes', '')));

        return new ConnectionTestResult(true, array_values(array_diff(self::SCOPES, $granted)));
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $this->calls[] = [$operation, $input, $context->idempotencyKey()];
        if (isset($input['sleepMs'])) {
            usleep((int) $input['sleepMs'] * 1000);
        }
        if (isset($input['status'])) {
            throw ConnectorError::fromHttpStatus((int) $input['status'], "Fake system answered {$input['status']}.", $input['retryAfter'] ?? null, $this->limits());
        }
        switch ($operation) {
            case 'create_item':
                $id = 'item-' . ($input['name'] ?? '');

                return !empty($input['exists'])
                    ? OperationResult::outcome('already_exists', ['id' => $id])
                    : OperationResult::success(['id' => $id]);
            case 'get_item':
                return OperationResult::success(['id' => (string) ($input['id'] ?? ''), 'name' => 'Item']);
            case 'create_record':
                // noRemoteId: a create that breaks its contract by returning no remote id.
                $key = 'REC-' . ($input['title'] ?? '');

                return OperationResult::success(!empty($input['noRemoteId']) ? [] : [
                    'remoteId' => 'rec-' . ($input['title'] ?? ''),
                    'remoteKey' => $key,
                    'remoteUrl' => 'https://fake.example/records/' . rawurlencode($key),
                ]);
            case 'update_record':
                return OperationResult::success(['remoteId' => (string) ($input['remoteId'] ?? '')]);
            case 'comment_record':
                return OperationResult::success([]);
            default:
                throw ConnectorError::nonRetryable("Fake system has no operation {$operation}.");
        }
    }

    /**
     * {@inheritdoc}
     */
    public function preview(string $operation, array $input, ExecutionContext $context): RequestPreview
    {
        $connection = $context->connection();
        $headers = ['Authorization' => 'Bearer ' . (string) $connection->secret('token')];
        switch ($operation) {
            case 'create_item':
                return new RequestPreview('POST', 'https://fake.example/items', $headers, ['name' => (string) ($input['name'] ?? '')], $connection->secretValues());
            case 'create_record':
                return new RequestPreview('POST', 'https://fake.example/records', $headers, ['title' => (string) ($input['title'] ?? '')], $connection->secretValues());
            case 'update_record':
            case 'comment_record':
                return new RequestPreview('PUT', 'https://fake.example/records/' . rawurlencode((string) ($input['remoteId'] ?? '')), $headers, ['title' => (string) ($input['title'] ?? '')], $connection->secretValues());
            case 'get_item':
                return new RequestPreview('GET', 'https://fake.example/items/' . rawurlencode((string) ($input['id'] ?? '')), $headers, null, $connection->secretValues());
            default:
                throw ConnectorError::nonRetryable("Fake system has no operation {$operation}.");
        }
    }

    /**
     * {@inheritdoc}
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
    {
        $secret = $context->connection()->secret('webhookSecret');
        $signature = $request->header('X-Fake-Signature');
        if ($secret === null || $secret === '' || $signature === null) {
            return false;
        }

        return hash_equals(self::sign($request->body(), $secret), $signature);
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        $payload = json_decode($request->body(), true);
        $delivery = (string) $request->header('X-Fake-Delivery');
        $type = (string) $request->header('X-Fake-Event');
        if (!is_array($payload) || $delivery === '' || $type === '') {
            throw ConnectorError::nonRetryable('Fake system delivery has no delivery id, event type or JSON body.');
        }

        // A payload with an id is about that fake record, which flows may have linked to a Gaia record (Integrations D-015).
        $remoteId = is_string($payload['id'] ?? null) && trim($payload['id']) !== '' ? $payload['id'] : null;

        return new WebhookEvent($delivery, $type, $payload, $remoteId === null ? null : self::RECORD, $remoteId);
    }

    /**
     * The signature header value the fake system sends for a body.
     *
     * @param string $body
     * @param string $secret
     * @return string
     */
    public static function sign(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /**
     * @return array[] Each execute() call as [operation, input, idempotencyKey]
     */
    public function calls(): array
    {
        return $this->calls;
    }
}
