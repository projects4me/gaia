<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\Execution\ExecuteResult;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Workflows\ConnectorStepResumer;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use PHPUnit\Framework\TestCase;

/**
 * Tests how a connector_action step is resumed with its call's result (Workflows D-015): an output by `done`, a business
 * outcome by its port, a failure with its class (timeout kept, rate limited counted as retryable).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorStepResumerTest extends TestCase
{
    public function testAnOutputResumesByDone()
    {
        $this->assertSame(
            [['resume', 's-1', 'done', ['id' => 'x']]],
            $this->resumed(ExecuteResult::of(OperationResult::success(['id' => 'x'])))
        );
    }

    public function testABusinessOutcomeResumesByItsPort()
    {
        $this->assertSame(
            [['resume', 's-1', 'already_exists', ['id' => 'x']]],
            $this->resumed(ExecuteResult::of(OperationResult::outcome('already_exists', ['id' => 'x'])))
        );
    }

    public function testAFailureResumesWithItsClass()
    {
        $this->assertSame(
            [['fail', 's-1', 'needs_attention', 'Refused.']],
            $this->resumed(ExecuteResult::failed('needs_attention', 'Refused.'))
        );
        $this->assertSame(
            [['fail', 's-1', 'timeout', 'Too slow.']],
            $this->resumed(ExecuteResult::failed(ExecuteResult::TIMEOUT, 'Too slow.'))
        );
        $this->assertSame(
            [['fail', 's-1', 'retryable', 'Slow down.']],
            $this->resumed(ExecuteResult::failed('rate_limited', 'Slow down.'))
        );
    }

    /**
     * @param ExecuteResult $result
     * @return array[] What the queued resumer was asked to do
     */
    private function resumed(ExecuteResult $result): array
    {
        $queued = new class extends QueuedStepResumer {
            public $calls = [];

            public function resume($stepId, $port, array $outputs)
            {
                $this->calls[] = ['resume', $stepId, $port, $outputs];
            }

            public function fail($stepId, $class, $message)
            {
                $this->calls[] = ['fail', $stepId, $class, $message];
            }
        };
        (new ConnectorStepResumer($queued))->resume('s-1', $result);

        return $queued->calls;
    }
}
