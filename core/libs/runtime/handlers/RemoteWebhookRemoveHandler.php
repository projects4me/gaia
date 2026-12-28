<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookCalls;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookJobs;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRemoval;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRows;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs `integration.webhook.remove` jobs (Integrations D-017): each deletes a removing Integrationwebhook from its
 * connection's remote through RemoteWebhookRemoval, then soft-deletes the row, inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRemoveHandler implements JobHandler
{
    /**
     * @var RemoteWebhookRemoval|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $removal;

    /**
     * @param RemoteWebhookRemoval|null $removal
     */
    public function __construct(?RemoteWebhookRemoval $removal = null)
    {
        $this->removal = $removal;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return RemoteWebhookJobs::REMOVE;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->removal()->run($job->payload(), $context);
    }

    /**
     * @return RemoteWebhookRemoval
     */
    private function removal(): RemoteWebhookRemoval
    {
        if ($this->removal === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->removal = new RemoteWebhookRemoval(new RemoteWebhookRows($db), RemoteWebhookCalls::on($db));
        }

        return $this->removal;
    }
}
