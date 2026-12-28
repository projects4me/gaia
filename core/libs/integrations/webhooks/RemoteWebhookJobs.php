<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;

/**
 * Queues the jobs that create and delete an Integrationwebhook on its remote (Integrations D-017): on the external
 * lane, under the connection's concurrency key `connection:<id>` (so a paused connection or an open circuit holds
 * them, D-009) and the workspace's group key `workspace:<id>`, keyed by the webhook so a live job is queued once. The
 * caller queues inside the transaction that saves the row.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteWebhookJobs
{
    public const REGISTER = 'integration.webhook.register';
    public const REMOVE = 'integration.webhook.remove';
    public const LANE = IntegrationExecuteJob::LANE;

    private JobQueue $jobs;

    /**
     * @param JobQueue $jobs On the connection of the save's transaction
     */
    public function __construct(JobQueue $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * @param string $webhookId
     * @param string $connectionId
     * @param string $workspaceId
     * @return void
     */
    public function register(string $webhookId, string $connectionId, string $workspaceId): void
    {
        $this->jobs->enqueue(self::job(self::REGISTER, $webhookId, $connectionId, $workspaceId));
    }

    /**
     * @param string $webhookId
     * @param string $connectionId
     * @param string $workspaceId
     * @return void
     */
    public function remove(string $webhookId, string $connectionId, string $workspaceId): void
    {
        $this->jobs->enqueue(self::job(self::REMOVE, $webhookId, $connectionId, $workspaceId));
    }

    /**
     * @param array $payload A job's payload
     * @return string The webhook it names, or '' when it names none
     */
    public static function webhookId(array $payload): string
    {
        return isset($payload['webhookId']) && is_string($payload['webhookId']) ? trim($payload['webhookId']) : '';
    }

    private static function job(string $kind, string $webhookId, string $connectionId, string $workspaceId): NewJob
    {
        return new NewJob(self::LANE, $kind, ['webhookId' => $webhookId], [
            'idempotencyKey' => $kind . ':' . $webhookId,
            'concurrencyKey' => IntegrationExecuteJob::concurrencyKey($connectionId),
            'groupKey' => IntegrationExecuteJob::groupKey($workspaceId),
        ]);
    }
}
