<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocassistLimits;
use Gaia\Libraries\Docs\DocassistUsage;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DocassistLimits: each limit under, at and over, empty limits skipped, the checking order, the lock
 * and the rate and budget windows.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistLimitsTest extends TestCase
{
    /**
     * @return array
     */
    public static function limitCases()
    {
        return [
            'user rate under' => ['userRequestsPerHour', 3, ['userRequests' => 2], null],
            'user rate at' => ['userRequestsPerHour', 3, ['userRequests' => 3], 'user_rate'],
            'user rate over' => ['userRequestsPerHour', 3, ['userRequests' => 4], 'user_rate'],
            'project rate under' => ['projectRequestsPerHour', 10, ['projectRequests' => 9], null],
            'project rate at' => ['projectRequestsPerHour', 10, ['projectRequests' => 10], 'project_rate'],
            'project rate over' => ['projectRequestsPerHour', 10, ['projectRequests' => 11], 'project_rate'],
            'user budget under' => ['userBudgetUsd', 5.0, ['userCost' => 4.99], null],
            'user budget at' => ['userBudgetUsd', 5.0, ['userCost' => 5.0], 'user_budget'],
            'user budget over' => ['userBudgetUsd', 5.0, ['userCost' => 5.5], 'user_budget'],
            'project budget under' => ['projectBudgetUsd', 50.0, ['projectCost' => 49.5], null],
            'project budget at' => ['projectBudgetUsd', 50.0, ['projectCost' => 50.0], 'project_budget'],
            'project budget over' => ['projectBudgetUsd', 50.0, ['projectCost' => 70.0], 'project_budget'],
            'zero refuses' => ['userRequestsPerHour', 0, [], 'user_rate'],
        ];
    }

    /**
     * @dataProvider limitCases
     * @param  string      $field
     * @param  int|float   $limit
     * @param  array       $used
     * @param  string|null $expected
     * @return void
     */
    public function testEachLimitUnderAtAndOver($field, $limit, array $used, $expected)
    {
        $usage = new FakeDocassistUsage($used);

        $hit = (new DocassistLimits($usage))->check($this->settings([$field => $limit]), 'user-1', $this->now());

        $this->assertSame($expected === null ? null : ['reason' => $expected, 'limit' => $limit], $hit);
    }

    /**
     * @return void
     */
    public function testNoLimitsSetAllowsWithoutLockingOrCounting()
    {
        $usage = new FakeDocassistUsage(['userRequests' => 1000, 'projectCost' => 1000.0]);

        $this->assertNull((new DocassistLimits($usage))->check($this->settings([]), 'user-1', $this->now()));
        $this->assertSame([], $usage->calls);
    }

    /**
     * @return void
     */
    public function testEmptyLimitsAreSkipped()
    {
        $usage = new FakeDocassistUsage(['userRequests' => 1000, 'projectCost' => 1000.0]);

        $hit = (new DocassistLimits($usage))->check(
            $this->settings(['userRequestsPerHour' => null, 'projectBudgetUsd' => '', 'userBudgetUsd' => 1.0]),
            'user-1',
            $this->now()
        );

        $this->assertNull($hit);
        $this->assertSame(['lock', 'cost:user'], $this->kinds($usage));
    }

    /**
     * @return void
     */
    public function testTheFirstLimitHitInOrderIsTheAnswerAndTheLockComesFirst()
    {
        $usage = new FakeDocassistUsage(['userRequests' => 1, 'projectRequests' => 9, 'userCost' => 9.0, 'projectCost' => 9.0]);
        $settings = $this->settings([
            'userRequestsPerHour' => 5, 'projectRequestsPerHour' => 5, 'userBudgetUsd' => 1.0, 'projectBudgetUsd' => 1.0,
        ]);

        $hit = (new DocassistLimits($usage))->check($settings, 'user-1', $this->now());

        $this->assertSame(['reason' => 'project_rate', 'limit' => 5], $hit);
        $this->assertSame(['lock', 'requests:user', 'requests:project'], $this->kinds($usage));
        $this->assertSame('project-1', $usage->calls[0][1]);
    }

    /**
     * @return void
     */
    public function testRateCountsTheRollingHourAndBudgetTheUtcCalendarMonth()
    {
        $usage = new FakeDocassistUsage([]);
        $settings = $this->settings(['userRequestsPerHour' => 5, 'projectBudgetUsd' => 1.0]);
        $now = new \DateTimeImmutable('2026-03-01 00:30:00', new \DateTimeZone('UTC'));

        (new DocassistLimits($usage))->check($settings, 'user-1', $now);

        $this->assertSame(['requests', 'project-1', 'user-1', '2026-02-28 23:30:00'], $usage->calls[1]);
        $this->assertSame(['cost', 'project-1', null, '2026-03-01 00:00:00'], $usage->calls[2]);
    }

    /**
     * @return void
     */
    public function testTheMonthIsTheUtcMonthWhateverTheClockZone()
    {
        $usage = new FakeDocassistUsage([]);
        $now = new \DateTimeImmutable('2026-04-01 03:00:00', new \DateTimeZone('Asia/Karachi'));

        (new DocassistLimits($usage))->check($this->settings(['userBudgetUsd' => 1.0]), 'user-1', $now);

        $this->assertSame(['cost', 'project-1', 'user-1', '2026-03-01 00:00:00'], $usage->calls[1]);
    }

    /**
     * @return void
     */
    public function testTheRefusalNamesTheReasonAndTheLimit()
    {
        $text = DocassistLimits::describe(['reason' => 'user_budget', 'limit' => 2.5]);

        $this->assertStringContainsString('user_budget', $text);
        $this->assertStringContainsString('2.5', $text);
    }

    /**
     * A proactive run is checked against the budgets only: the rates are neither counted nor hit.
     *
     * @return void
     */
    public function testAnUnratedRunSkipsTheRatesButNotTheBudgets()
    {
        $usage = new FakeDocassistUsage(['userRequests' => 99, 'projectRequests' => 99, 'userCost' => 1.0]);
        $settings = $this->settings(['userRequestsPerHour' => 1, 'projectRequestsPerHour' => 1, 'userBudgetUsd' => 5.0]);

        $this->assertNull((new DocassistLimits($usage))->check($settings, 'user-1', $this->now(), false));
        $this->assertSame(['lock', 'cost:user'], $this->kinds($usage));

        $spent = new FakeDocassistUsage(['userRequests' => 0, 'userCost' => 5.0]);
        $hit = (new DocassistLimits($spent))->check($settings, 'user-1', $this->now(), false);
        $this->assertSame(['reason' => 'user_budget', 'limit' => 5.0], $hit);
    }

    /**
     * @return void
     */
    public function testUnratedRunWithOnlyRateLimitsIsAllowedWithoutLocking()
    {
        $usage = new FakeDocassistUsage(['userRequests' => 99]);

        $this->assertNull((new DocassistLimits($usage))->check($this->settings(['userRequestsPerHour' => 1]), 'user-1', $this->now(), false));
        $this->assertSame([], $usage->calls);
    }

    /**
     * @param  array $limits
     * @return object
     */
    private function settings(array $limits)
    {
        return (object) ($limits + [
            'projectId' => 'project-1',
            'userRequestsPerHour' => null,
            'projectRequestsPerHour' => null,
            'userBudgetUsd' => null,
            'projectBudgetUsd' => null,
        ]);
    }

    /**
     * @return \DateTimeImmutable
     */
    private function now()
    {
        return new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * @param  FakeDocassistUsage $usage
     * @return string[]
     */
    private function kinds(FakeDocassistUsage $usage)
    {
        return array_map(function ($call) {
            return $call[0] === 'lock' ? 'lock' : $call[0] . ':' . ($call[2] === null ? 'project' : 'user');
        }, $usage->calls);
    }
}

/**
 * Usage numbers given up front; records each call with its window start in UTC.
 */
class FakeDocassistUsage extends DocassistUsage
{
    /**
     * @var array
     */
    public $calls = [];

    /**
     * @var array
     */
    private $used;

    /**
     * @param array $used userRequests, projectRequests, userCost, projectCost
     */
    public function __construct(array $used)
    {
        $this->used = $used;
    }

    public function lock(string $projectId)
    {
        $this->calls[] = ['lock', $projectId];
    }

    public function requestsSince(string $projectId, ?string $userId, \DateTimeImmutable $since): int
    {
        $this->calls[] = ['requests', $projectId, $userId, $this->utc($since)];
        return (int) ($this->used[$userId === null ? 'projectRequests' : 'userRequests'] ?? 0);
    }

    public function costSince(string $projectId, ?string $userId, \DateTimeImmutable $since): float
    {
        $this->calls[] = ['cost', $projectId, $userId, $this->utc($since)];
        return (float) ($this->used[$userId === null ? 'projectCost' : 'userCost'] ?? 0);
    }

    private function utc(\DateTimeImmutable $time)
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
