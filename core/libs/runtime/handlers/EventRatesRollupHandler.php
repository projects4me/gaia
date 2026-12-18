<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Capacity\EventRateRollup;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs the capacity.eventrates job the hourly system schedule of that name queues (Runtime D-016, Clock D-001). Safe to
 * repeat: an hour is rolled up once.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventRatesRollupHandler implements JobHandler
{
    public const KIND = 'capacity.eventrates';

    /**
     * @var EventRateRollup|null Built on first use.
     */
    private $rollup;

    /**
     * @param EventRateRollup|null $rollup
     */
    public function __construct(?EventRateRollup $rollup = null)
    {
        $this->rollup = $rollup;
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
        if ($this->rollup === null) {
            $this->rollup = new EventRateRollup(\Phalcon\Di\Di::getDefault()->getShared('db'));
        }
        $this->rollup->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
