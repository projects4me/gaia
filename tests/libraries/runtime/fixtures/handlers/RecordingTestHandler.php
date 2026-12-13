<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime\Fixtures\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;

/**
 * Test handler for the kind test.record: runs the callback the test set, or does nothing.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RecordingTestHandler implements JobHandler
{
    /**
     * fn(Job $job, JobContext $context): void, set by the test.
     *
     * @var callable|null
     */
    public static $callback;

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return 'test.record';
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        if (self::$callback !== null) {
            (self::$callback)($job, $context);
        }
    }
}
