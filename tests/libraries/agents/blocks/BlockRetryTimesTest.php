<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockRetryTimes;
use Gaia\Libraries\Limits\LimitCatalog;
use PHPUnit\Framework\TestCase;

/**
 * When a block is retried by its class, and when the caps escalate it (Agent runtime D-004).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryTimesTest extends TestCase
{
    private const FIRST = '2027-01-01 10:00:00';

    public function testAContentionBlockIsRetriedAfterFifteenMinutes()
    {
        $this->assertSame('2027-01-01 10:15:00', $this->next('contention', 0, '2027-01-01 10:00:00'));
        $this->assertSame('2027-01-01 10:35:00', $this->next('contention', 2, '2027-01-01 10:20:00'));
    }

    public function testAServiceDownBlockIsRetriedAfterFifteenThirtyThenSixtyMinutes()
    {
        $times = $this->times(1440);

        $this->assertSame('2027-01-01 10:15:00', $this->next('service_down', 0, '2027-01-01 10:00:00', $times));
        $this->assertSame('2027-01-01 10:30:00', $this->next('service_down', 1, '2027-01-01 10:00:00', $times));
        $this->assertSame('2027-01-01 11:00:00', $this->next('service_down', 2, '2027-01-01 10:00:00', $times));
    }

    public function testBrokenAndOtherBlocksAreNeverRetried()
    {
        foreach (['broken', 'other'] as $class) {
            $this->assertNull($this->next($class, 0, self::FIRST));
            $this->assertSame("a {$class} block is not retried", $this->times()->escalation($class, 0, self::FIRST, $this->at(self::FIRST)));
        }
    }

    public function testThreeRetriesPerIssueAndSignatureAreTheMost()
    {
        $times = $this->times();

        $this->assertNull($times->escalation('contention', 2, self::FIRST, $this->at('2027-01-01 10:30:00')));
        $this->assertSame('3 of 3 retries were made', $times->escalation('contention', 3, self::FIRST, $this->at('2027-01-01 10:30:00')));
        $this->assertNull($this->next('contention', 3, '2027-01-01 10:30:00'));
    }

    public function testNoRetryComesTwoHoursAfterTheFirstReport()
    {
        $times = $this->times();

        $this->assertSame(
            'the block was first reported more than 120 minutes ago',
            $times->escalation('contention', 0, self::FIRST, $this->at('2027-01-01 12:00:00'))
        );
        // A retry that would fall after the window is not planned: the block is escalated at once.
        $this->assertNull($this->next('contention', 1, '2027-01-01 11:50:00'));
        $this->assertSame('2027-01-01 11:45:00', $this->next('contention', 1, '2027-01-01 11:30:00'));
    }

    public function testAWaitingRetryLooksAgainAfterFiveMinutes()
    {
        $this->assertEquals($this->at('2027-01-01 10:05:00'), $this->times()->rearmAt($this->at(self::FIRST)));
    }

    public function testTheLimitsCatalogHoldsTheDocumentedTimes()
    {
        $catalog = LimitCatalog::documented();
        $expected = [
            'agent.retry.contentionMinutes' => 15,
            'agent.retry.serviceDownMinutes' => 15,
            'agent.retry.serviceDownMaxMinutes' => 60,
            'agent.retry.rearmMinutes' => 5,
            'agent.retry.maxRetries' => 3,
            'agent.retry.windowMinutes' => 120,
        ];
        foreach ($expected as $key => $value) {
            $this->assertEquals($value, $catalog->get($key)->default(), $key);
        }
    }

    /**
     * @param  string               $class
     * @param  int                  $retries
     * @param  string               $now
     * @param  BlockRetryTimes|null $times
     * @return string|null
     */
    private function next(string $class, int $retries, string $now, ?BlockRetryTimes $times = null)
    {
        $at = ($times ?? $this->times())->nextRetryAt($class, $retries, self::FIRST, $this->at($now));

        return $at === null ? null : $at->format('Y-m-d H:i:s');
    }

    /**
     * @param  int $windowMinutes
     * @return BlockRetryTimes
     */
    private function times(int $windowMinutes = 120): BlockRetryTimes
    {
        return new BlockRetryTimes(15, 15, 60, 5, 3, $windowMinutes);
    }

    /**
     * @param  string $time
     * @return \DateTimeImmutable
     */
    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
