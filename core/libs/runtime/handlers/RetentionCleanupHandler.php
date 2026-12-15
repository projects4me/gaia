<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Retention\RetentionBatchScope;
use Gaia\Libraries\Retention\RetentionCleanup;
use Gaia\Libraries\Retention\RetentionSettings;
use Gaia\Libraries\Retention\RetentionTargets;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs the retention.cleanup job the system schedule of that name queues daily (PP-007, Runtime D-008, Clock D-001).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionCleanupHandler implements JobHandler
{
    /**
     * @var RetentionCleanup|null Built on first use.
     */
    private $cleanup;

    /**
     * @param RetentionCleanup|null $cleanup
     */
    public function __construct(?RetentionCleanup $cleanup = null)
    {
        $this->cleanup = $cleanup;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return RetentionCleanup::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        // The worker runs the job in one transaction under a lease: keep the lease between batches, and stop when it
        // is lost or the job is cancelled.
        $this->cleanup()->run(
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            function () use ($context) {
                return !$context->cancelled() && $context->renewLease();
            }
        );
    }

    /**
     * @return RetentionCleanup
     */
    private function cleanup(): RetentionCleanup
    {
        if ($this->cleanup === null) {
            $settings = RetentionSettings::fromSettings();
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $logger = $GLOBALS['logger'] ?? null;
            $this->cleanup = new RetentionCleanup(
                RetentionTargets::all($db, $settings),
                $settings,
                new RetentionBatchScope($db),
                $logger instanceof \Phalcon\Logger\LoggerInterface ? $logger : null
            );
        }

        return $this->cleanup;
    }
}
