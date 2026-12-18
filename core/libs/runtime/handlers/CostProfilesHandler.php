<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Capacity\CostProfiler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Runs the capacity.profiles job the daily system schedule of that name queues (Runtime D-018, Clock D-001). Safe to
 * repeat: each run replaces the profiles.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CostProfilesHandler implements JobHandler
{
    public const KIND = 'capacity.profiles';

    /**
     * @var CostProfiler|null Built on first use.
     */
    private $profiler;

    /**
     * @param CostProfiler|null $profiler
     */
    public function __construct(?CostProfiler $profiler = null)
    {
        $this->profiler = $profiler;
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
        if ($this->profiler === null) {
            $this->profiler = new CostProfiler(\Phalcon\Di\Di::getDefault()->getShared('db'));
        }
        $this->profiler->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
