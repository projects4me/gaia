<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockRetryDecision as D;
use Gaia\Libraries\Agents\Blocks\BlockRetryRules;
use Gaia\Libraries\Agents\Blocks\BlockRetryTimes;
use PHPUnit\Framework\TestCase;

/**
 * What a block's retry timer does when it fires (Agent runtime D-004), and who is expected to act on an issue.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryDecisionTest extends TestCase
{
    private const FIRST = '2027-01-01 10:00:00';

    public function testABlockThatIsNotOpenIsLeftAlone()
    {
        foreach (['retry_due', 'retrying', 'escalated', 'resolved'] as $status) {
            $this->assertSame([D::SKIP, null], $this->decide(['status' => $status]), $status);
        }
    }

    public function testWhileAPersonIsExpectedToActTheBlockWaits()
    {
        $this->assertSame([D::WAIT, null], $this->decide(['person' => true]));
        // Even a block that would be escalated waits for the person already on it.
        $this->assertSame([D::WAIT, null], $this->decide(['person' => true, 'class' => 'broken', 'retries' => 5]));
    }

    public function testABrokenOrOtherBlockIsEscalatedAtOnce()
    {
        $this->assertSame([D::ESCALATE, 'a broken block is not retried'], $this->decide(['class' => 'broken']));
        $this->assertSame([D::ESCALATE, 'a other block is not retried'], $this->decide(['class' => 'other']));
    }

    public function testBothCapsEscalate()
    {
        $this->assertSame([D::ESCALATE, '3 of 3 retries were made'], $this->decide(['retries' => 3]));
        $this->assertSame(
            [D::ESCALATE, 'the block was first reported more than 120 minutes ago'],
            $this->decide(['now' => '2027-01-01 12:00:01'])
        );
    }

    public function testARuntimeThatIsNotReadyReArmsTheTimerInFiveMinutes()
    {
        list($action, $at) = $this->decide(['ready' => false, 'class' => 'service_down']);

        $this->assertSame(D::REARM, $action);
        $this->assertSame('2027-01-01 10:20:00', $at->format('Y-m-d H:i:s'));
    }

    public function testAReadyRuntimeGetsTheRetryAndReadinessIsOnlyAskedThen()
    {
        $this->assertSame([D::RETRY, null], $this->decide(['class' => 'contention']));
        $this->assertSame([D::RETRY, null], $this->decide(['class' => 'service_down']));

        $asked = false;
        $ready = function () use (&$asked) {
            $asked = true;
            return true;
        };
        $this->decide(['class' => 'broken', 'readyCheck' => $ready]);
        $this->assertFalse($asked);
    }

    public function testAPersonIsExpectedOnAWaitingStatusOrWhenTheAgentIsNotTheAssignee()
    {
        $rules = new BlockRetryRules(['feedback', 'Pending'], 'feedback');

        $this->assertTrue($rules->personExpected('Feedback', 'agent-user', 'agent-user'));
        $this->assertTrue($rules->personExpected('pending', 'agent-user', 'agent-user'));
        $this->assertTrue($rules->personExpected('in_progress', 'someone', 'agent-user'));
        $this->assertTrue($rules->personExpected('in_progress', null, 'agent-user'));
        $this->assertFalse($rules->personExpected('in_progress', 'agent-user', 'agent-user'));
        $this->assertSame('feedback', $rules->escalationStatus());
    }

    /**
     * @param  array $case status, class, retries, person, ready, readyCheck, now
     * @return array
     */
    private function decide(array $case): array
    {
        $ready = $case['ready'] ?? true;
        $readyCheck = $case['readyCheck'] ?? function () use ($ready) {
            return $ready;
        };

        return (new D(new BlockRetryTimes(15, 15, 60, 5, 3, 120)))->decide(
            $case['status'] ?? 'open',
            $case['class'] ?? 'contention',
            $case['retries'] ?? 0,
            self::FIRST,
            $case['person'] ?? false,
            $readyCheck,
            new \DateTimeImmutable($case['now'] ?? '2027-01-01 10:15:00', new \DateTimeZone('UTC'))
        );
    }
}
