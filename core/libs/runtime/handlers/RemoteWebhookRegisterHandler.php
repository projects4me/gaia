<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookCalls;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookJobs;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRegistration;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRows;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs `integration.webhook.register` jobs (Integrations D-017): each creates a pending Integrationwebhook on its
 * connection's remote through RemoteWebhookRegistration, inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookRegisterHandler implements JobHandler
{
    /**
     * @var RemoteWebhookRegistration|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $registration;

    /**
     * @param RemoteWebhookRegistration|null $registration
     */
    public function __construct(?RemoteWebhookRegistration $registration = null)
    {
        $this->registration = $registration;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return RemoteWebhookJobs::REGISTER;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->registration()->run($job->payload(), $context);
    }

    /**
     * @return RemoteWebhookRegistration
     */
    private function registration(): RemoteWebhookRegistration
    {
        if ($this->registration === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->registration = new RemoteWebhookRegistration(new RemoteWebhookRows($db), RemoteWebhookCalls::on($db));
        }

        return $this->registration;
    }
}
