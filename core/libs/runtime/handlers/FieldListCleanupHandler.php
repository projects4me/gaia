<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Integrations\Jobs\FieldListCleanup;

/**
 * Runs the integrationfieldlist.cleanup job the system schedule of that name queues daily (Integrations D-029, Clock D-001).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListCleanupHandler implements JobHandler
{
    /**
     * @var FieldListCleanup|null Built on first use.
     */
    private $cleanup;

    /**
     * @param FieldListCleanup|null $cleanup
     */
    public function __construct(?FieldListCleanup $cleanup = null)
    {
        $this->cleanup = $cleanup;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return FieldListCleanup::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $cleanup = $this->cleanup ?? new FieldListCleanup(\Phalcon\Di\Di::getDefault()->getShared('db'));
        $removed = $cleanup->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $logger = $GLOBALS['logger'] ?? null;
        if ($logger instanceof \Phalcon\Logger\LoggerInterface) {
            $logger->info(FieldListCleanup::KIND, ['removed' => $removed]);
        }
    }
}
