<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\Execution\DeliveryText;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * Runs an `integration.webhook.remove` job (Integrations D-017): deletes a `removing` Integrationwebhook from its
 * connection's remote through RegistersWebhooks, then soft-deletes the row, in the job's transaction. A remote answer
 * of 404 counts as removed. A row with no remote id (never registered) and a row whose connection no longer exists
 * (its hook URL refuses every delivery, D-007) or whose connector cannot reach the remote's webhooks (unknown, or without
 * RegistersWebhooks) are soft-deleted without a call. A row that is gone or no longer
 * `removing` is left alone. A connector error fails the attempt with its runtime class and its message masked; once
 * the job is dead the row is set `failed` with the masked message, so an admin can delete it again.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRemoval
{
    public const FAILED_PREFIX = 'Removing the webhook from the remote failed: ';

    private RemoteWebhookRows $rows;
    private RemoteWebhookCalls $calls;

    /**
     * @param RemoteWebhookRows $rows
     * @param RemoteWebhookCalls $calls
     */
    public function __construct(RemoteWebhookRows $rows, RemoteWebhookCalls $calls)
    {
        $this->rows = $rows;
        $this->calls = $calls;
    }

    /**
     * @param array $payload webhookId
     * @param JobContext $context
     * @return void
     * @throws JobDeferred While the connection holds its jobs
     * @throws JobError When the attempt failed
     */
    public function run(array $payload, JobContext $context): void
    {
        $id = RemoteWebhookJobs::webhookId($payload);
        if ($id === '') {
            throw new NonRetryableJobError('An ' . RemoteWebhookJobs::REMOVE . ' job needs a webhookId.');
        }
        if ($context->cancelled()) {
            return;
        }
        $text = new DeliveryText([]);
        $context->afterFailure(function (JobFailure $failure) use ($id, &$text) {
            if ($failure->isDead()) {
                $this->rows->fail($id, RemoteWebhookStatus::REMOVING, self::FAILED_PREFIX . $text->mask($failure->error()));
            }
        });

        $webhook = $this->rows->lock($id);
        if ($webhook === null || $webhook['status'] !== RemoteWebhookStatus::REMOVING) {
            return;
        }
        $remoteId = trim((string) $webhook['remoteWebhookId']);
        $call = $remoteId === '' ? null : $this->prepare((string) $webhook['connectionId']);
        if ($call !== null) {
            $text = $call->text();
            try {
                $call->connector()->removeWebhook($call->connection(), $remoteId);
            } catch (ConnectorError $error) {
                if ($error->httpStatus() !== 404) {
                    throw $error->withMessage((string) $text->mask($error->getMessage()))->toJobError();
                }
            }
        }
        $this->rows->removed($id);
    }

    /**
     * @param string $connectionId
     * @return RemoteWebhookCall|null Null when the connection is gone or its connector cannot reach the remote's webhooks
     * @throws JobDeferred While the connection holds its jobs
     * @throws NonRetryableJobError When the call cannot be made yet
     */
    private function prepare(string $connectionId): ?RemoteWebhookCall
    {
        try {
            return $this->calls->prepare($connectionId);
        } catch (WebhooksUnsupported $unsupported) {
            return null;
        }
    }
}
