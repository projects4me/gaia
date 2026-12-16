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
            [['resume', 's-1', 'done', ['id' => 'x'], null]],
            $this->resumed(ExecuteResult::of(OperationResult::success(['id' => 'x'])))
        );
    }

    public function testABusinessOutcomeResumesByItsPort()
    {
        $this->assertSame(
            [['resume', 's-1', 'already_exists', ['id' => 'x'], null]],
            $this->resumed(ExecuteResult::of(OperationResult::outcome('already_exists', ['id' => 'x'])))
        );
    }

    public function testAFailureResumesWithItsClass()
    {
        $this->assertSame(
            [['fail', 's-1', 'needs_attention', 'Refused.', null]],
            $this->resumed(ExecuteResult::failed('needs_attention', 'Refused.'))
        );
        $this->assertSame(
            [['fail', 's-1', 'timeout', 'Too slow.', null]],
            $this->resumed(ExecuteResult::failed(ExecuteResult::TIMEOUT, 'Too slow.'))
        );
        $this->assertSame(
            [['fail', 's-1', 'retryable', 'Slow down.', null]],
            $this->resumed(ExecuteResult::failed('rate_limited', 'Slow down.'))
        );
    }

    public function testACallsTimeIsPassedOnToTheStep()
    {
        $result = ExecuteResult::of(OperationResult::success(['id' => 'x']))->withDurationMs(240);

        $this->assertSame([['resume', 's-1', 'done', ['id' => 'x'], 240]], $this->resumed($result));
    }

    /**
     * @param ExecuteResult $result
     * @return array[] What the queued resumer was asked to do
     */
    private function resumed(ExecuteResult $result): array
    {
        $queued = new class extends QueuedStepResumer {
            public $calls = [];

            public function resume($stepId, $port, array $outputs, $externalMs = null)
            {
                $this->calls[] = ['resume', $stepId, $port, $outputs, $externalMs];
            }

            public function fail($stepId, $class, $message, $externalMs = null)
            {
                $this->calls[] = ['fail', $stepId, $class, $message, $externalMs];
            }
        };
        (new ConnectorStepResumer($queued))->resume('s-1', $result);

        return $queued->calls;
    }
}
