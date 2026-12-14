<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Docs\DocsReconcileHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Runs the docs.reconcile job the system schedule of that name queues (Docs D-010, Clock D-001): version retention and
 * orphan states, within the job's time budget. Safe to repeat; the work left is found by the next run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocsReconcileJobHandler implements JobHandler
{
    public const KIND = 'docs.reconcile';

    /**
     * The share of the job's time budget the reconcile may use; the rest is a margin.
     */
    private const BUDGET_SHARE = 0.8;

    /**
     * @var DocsReconcileHandler|null
     */
    private $reconcile;

    /**
     * @param DocsReconcileHandler|null $reconcile
     */
    public function __construct(?DocsReconcileHandler $reconcile = null)
    {
        $this->reconcile = $reconcile;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        // Stop a margin before the budget so the job completes instead of being interrupted.
        $seconds = max(1, (int) (RuntimeConfig::fromSettings()->timeBudgetSeconds(self::KIND) * self::BUDGET_SHARE));
        $result = ($this->reconcile ?? new DocsReconcileHandler())->run($now, $now->modify('+' . $seconds . ' seconds'));
        $logger = $GLOBALS['logger'] ?? null;
        if ($logger instanceof \Phalcon\Logger\LoggerInterface) {
            $logger->info('docs.reconcile', $result);
        }
    }
}
