<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocassistUsage;
use PHPUnit\Framework\TestCase;

/**
 * Tests DocassistUsage against the test database: rejected rows are not counted for a rate, a budget sums the cost
 * from the window start, and the scope is the project (and the user when given).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistUsageTest extends TestCase
{
    private const PROJECT = 'dausage-project-1';
    private const OTHER = 'dausage-project-2';

    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        while ($db->isUnderTransaction()) {
            $db->rollback();
        }
        $this->purge();
    }

    public function testRejectedRowsAndRowsBeforeTheWindowAreNotCounted(): void
    {
        $this->seed('a', self::PROJECT, 'user-1', 'queued', '2026-06-15 11:30:00');
        $this->seed('b', self::PROJECT, 'user-1', 'done', '2026-06-15 11:00:00');
        $this->seed('c', self::PROJECT, 'user-1', 'rejected', '2026-06-15 11:45:00');
        $this->seed('d', self::PROJECT, 'user-1', 'done', '2026-06-15 10:59:59');
        $this->seed('e', self::PROJECT, 'user-2', 'failed', '2026-06-15 11:50:00');
        $this->seed('f', self::OTHER, 'user-1', 'queued', '2026-06-15 11:50:00');

        $usage = new DocassistUsage();
        $since = $this->at('2026-06-15 11:00:00');

        $this->assertSame(2, $usage->requestsSince(self::PROJECT, 'user-1', $since));
        $this->assertSame(3, $usage->requestsSince(self::PROJECT, null, $since));
    }

    public function testProactiveRunsCountForTheBudgetButNotTheRate(): void
    {
        $this->seed('a', self::PROJECT, 'user-1', 'queued', '2026-06-15 11:30:00');
        $this->seed('b', self::PROJECT, 'user-1', 'done', '2026-06-15 11:40:00', 0.5, 'proactive');
        $this->seed('c', self::PROJECT, 'user-1', 'running', '2026-06-15 11:45:00', null, 'proactive');

        $usage = new DocassistUsage();
        $since = $this->at('2026-06-15 11:00:00');

        $this->assertSame(1, $usage->requestsSince(self::PROJECT, 'user-1', $since));
        $this->assertSame(1, $usage->requestsSince(self::PROJECT, null, $since));
        $this->assertEqualsWithDelta(0.5, $usage->costSince(self::PROJECT, 'user-1', $since), 0.0001);
    }

    public function testBudgetSumsTheCostFromTheMonthStart(): void
    {
        $this->seed('a', self::PROJECT, 'user-1', 'done', '2026-06-01 00:00:00', 1.25);
        $this->seed('b', self::PROJECT, 'user-1', 'failed', '2026-06-20 08:00:00', 0.5);
        $this->seed('c', self::PROJECT, 'user-1', 'done', '2026-05-31 23:59:59', 100.0);
        $this->seed('d', self::PROJECT, 'user-2', 'done', '2026-06-10 08:00:00', 2.0);
        $this->seed('e', self::PROJECT, 'user-2', 'queued', '2026-06-10 09:00:00');
        $this->seed('f', self::OTHER, 'user-1', 'done', '2026-06-10 08:00:00', 7.0);

        $usage = new DocassistUsage();
        $since = $this->at('2026-06-01 00:00:00');

        $this->assertEqualsWithDelta(1.75, $usage->costSince(self::PROJECT, 'user-1', $since), 0.0001);
        $this->assertEqualsWithDelta(3.75, $usage->costSince(self::PROJECT, null, $since), 0.0001);
        $this->assertSame(0.0, $usage->costSince('dausage-nobody', null, $since));
    }

    public function testTheLockNeedsATransaction(): void
    {
        $this->expectException(\LogicException::class);

        (new DocassistUsage())->lock(self::PROJECT);
    }

    public function testTheLockIsTakenInsideATransaction(): void
    {
        $db = $this->db();
        $db->begin();
        (new DocassistUsage())->lock(self::PROJECT);
        $db->rollback();

        $this->assertFalse($db->isUnderTransaction());
    }

    private function seed(string $id, string $projectId, string $userId, string $status, string $created, ?float $cost = null, string $kind = 'ask'): void
    {
        $this->db()->execute(
            'INSERT INTO docassists (id, "docId", "projectId", kind, status, "requestedBy", "agentId", "agentUserId", "costUsd", "createdUser", "createdUserName", "dateCreated", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'dausage\', ?, false)',
            ['dausage-' . $id, 'dausage-doc', $projectId, $kind, $status, $userId, 'dausage-agent', 'dausage-agent-user', $cost, $userId, $created]
        );
    }

    private function at(string $utc): \DateTimeImmutable
    {
        return new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    private function purge(): void
    {
        $this->db()->execute('DELETE FROM docassists WHERE "projectId" IN (?, ?)', [self::PROJECT, self::OTHER]);
    }

    private function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
