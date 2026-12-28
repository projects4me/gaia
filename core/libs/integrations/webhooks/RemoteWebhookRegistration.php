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
 * Runs an `integration.webhook.register` job (Integrations D-017): creates a `pending` Integrationwebhook on its
 * connection's remote through RegistersWebhooks and stores the remote id with status `active`, in the job's
 * transaction. The remote is given the callback URL with the row's id as its `webhook` value (CallbackUrl::forWebhook,
 * D-018), and the row is held only FOR KEY SHARE (RemoteWebhookRows::claim), so the handshake the remote sends during
 * the call can store its secret on it. A row that is gone or no longer pending (deleted meanwhile) is left alone. A connector error fails
 * the attempt with its runtime class and its message masked, so the runtime retries it or makes the job dead
 * (Runtime D-003); once the job is dead, from any failure, the row is set `failed` with the masked message, after the
 * rollback (JobContext::afterFailure). A connection that no longer exists fails the row at once.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRegistration
{
    public const FAILED_PREFIX = 'Registering the webhook on the remote failed: ';
    public const CONNECTION_GONE = 'The connection of this webhook no longer exists.';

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
            throw new NonRetryableJobError('An ' . RemoteWebhookJobs::REGISTER . ' job needs a webhookId.');
        }
        if ($context->cancelled()) {
            return;
        }
        $text = new DeliveryText([]);
        $context->afterFailure(function (JobFailure $failure) use ($id, &$text) {
            if ($failure->isDead()) {
                $this->rows->fail($id, RemoteWebhookStatus::PENDING, self::FAILED_PREFIX . $text->mask($failure->error()));
            }
        });

        $webhook = $this->rows->claim($id);
        if ($webhook === null || $webhook['status'] !== RemoteWebhookStatus::PENDING) {
            return;
        }
        $call = $this->calls->prepare((string) $webhook['connectionId']);
        if ($call === null) {
            $this->rows->fail($id, RemoteWebhookStatus::PENDING, self::CONNECTION_GONE);
            return;
        }
        $text = $call->text();
        try {
            $remote = $call->connector()->registerWebhook(
                $call->connection(),
                (string) $webhook['scope'],
                CallbackUrl::forWebhook((string) $webhook['callbackUrl'], $id)
            );
        } catch (ConnectorError $error) {
            throw $error->withMessage((string) $text->mask($error->getMessage()))->toJobError();
        } catch (\InvalidArgumentException $badId) {
            // The connector built a RemoteWebhook the row cannot hold: asking again gives the same answer.
            throw new NonRetryableJobError((string) $text->mask($badId->getMessage()), 0, $badId);
        }
        $this->rows->activate($id, $remote->id());
    }
}
