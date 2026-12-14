<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowSnapshot;
use Gaia\Libraries\Workflows\WorkflowVersionBackfill;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;
use function Gaia\Libraries\Utils\create_guid;

/**
 * WorkflowVersionBackfill against the test database, inside a transaction rolled back after each test: an Active
 * workflow without a version gets one of its current graph, numbered with its current version, its running and
 * waiting runs are pinned to it, and running the backfill again changes nothing.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowVersionBackfillTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $projectId;

    /**
     * @var string
     */
    private $userId;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $project = $this->db->fetchOne('SELECT id FROM projects WHERE deleted = 0 ORDER BY id LIMIT 1', Enum::FETCH_ASSOC);
        $user = $this->db->fetchOne('SELECT id FROM users ORDER BY id LIMIT 1', Enum::FETCH_ASSOC);
        if (!$project || !$user) {
            $this->markTestSkipped('The test database needs a project and a user.');
        }
        $this->projectId = (string) $project['id'];
        $this->userId = (string) $user['id'];
        $this->db->begin();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    /**
     * @return void
     */
    public function testAnActiveWorkflowGetsItsCurrentGraphAsItsVersionAndItsLiveRunsArePinned()
    {
        $workflowId = $this->workflow('Active', 3);
        $this->node($workflowId, 'n-trigger', 'trigger', 'issue.created', '{"b":1,"a":2}', 10, 20);
        $this->node($workflowId, 'n-end', 'action', 'end', '', null, null);
        $this->edge($workflowId, 'e-1', 'n-trigger', 'next', 'n-end');
        $waiting = $this->runRow($workflowId, 'waiting');
        $running = $this->runRow($workflowId, 'running');
        $completed = $this->runRow($workflowId, 'completed');

        $done = $this->backfill()->run();

        $this->assertContains($workflowId, $done);
        $versions = $this->versions($workflowId);
        $this->assertCount(1, $versions);
        $version = $versions[0];
        $this->assertSame(3, (int) $version['number']);
        $this->assertSame($this->userId, $version['publishedBy']);
        $graph = json_decode($version['graph'], true);
        $this->assertSame(['n-end', 'n-trigger'], array_column($graph['nodes'], 'id'));
        $this->assertSame(['b' => 1, 'a' => 2], $graph['nodes'][1]['config']);
        $this->assertSame(10, $graph['nodes'][1]['positionX']);
        $this->assertSame(
            [['id' => 'e-1', 'fromNodeId' => 'n-trigger', 'fromPort' => 'next', 'toNodeId' => 'n-end']],
            $graph['edges']
        );
        $snapshots = new WorkflowSnapshot();
        $this->assertSame($snapshots->hash($graph), $version['graphHash']);

        $this->assertSame([$version['id'], 3], $this->pin($waiting));
        $this->assertSame([$version['id'], 3], $this->pin($running));
        $this->assertSame([null, 1], $this->pin($completed));
    }

    /**
     * @return void
     */
    public function testRunningItAgainChangesNothing()
    {
        $workflowId = $this->workflow('Active', 2);
        $this->node($workflowId, 'n-trigger', 'trigger', 'issue.created', '', null, null);
        $this->backfill()->run();
        $first = $this->versions($workflowId);

        $done = $this->backfill()->run();

        $this->assertNotContains($workflowId, $done);
        $this->assertSame($first, $this->versions($workflowId));
    }

    /**
     * @return void
     */
    public function testWorkflowsThatAreNotActiveAreLeftAlone()
    {
        $draft = $this->workflow('Draft', 0);
        $disabled = $this->workflow('Disabled', 4);

        $this->backfill()->run();

        $this->assertSame([], $this->versions($draft));
        $this->assertSame([], $this->versions($disabled));
    }

    /**
     * @return WorkflowVersionBackfill
     */
    private function backfill(): WorkflowVersionBackfill
    {
        return new WorkflowVersionBackfill($this->db);
    }

    /**
     * @param  string $status
     * @param  int    $version
     * @return string
     */
    private function workflow(string $status, int $version): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workflows (id, name, status, scope, version, deleted, "createdUser", "createdUserName",'
            . ' "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, ?, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [$id, 'Backfill test ' . $id, $status, json_encode([$this->projectId]), $version, $this->userId, $this->userId]
        );

        return $id;
    }

    /**
     * @param  string   $workflowId
     * @param  string   $suffix
     * @param  string   $category
     * @param  string   $kind
     * @param  string   $config
     * @param  int|null $x
     * @param  int|null $y
     * @return void
     */
    private function node(string $workflowId, string $suffix, string $category, string $kind, string $config, ?int $x, ?int $y): void
    {
        $this->db->execute(
            'INSERT INTO workflow_nodes (id, "workflowId", category, kind, name, config, "positionX", "positionY", deleted,'
            . ' "createdUser", "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [$suffix, $workflowId, $category, $kind, $suffix, $config, $x, $y, $this->userId, $this->userId]
        );
    }

    /**
     * @param  string $workflowId
     * @param  string $id
     * @param  string $from
     * @param  string $port
     * @param  string $to
     * @return void
     */
    private function edge(string $workflowId, string $id, string $from, string $port, string $to): void
    {
        $this->db->execute(
            'INSERT INTO workflow_edges (id, "workflowId", "fromNodeId", "fromPort", "toNodeId", deleted, "createdUser",'
            . ' "createdUserName", "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, ?, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [$id, $workflowId, $from, $port, $to, $this->userId, $this->userId]
        );
    }

    /**
     * @param  string $workflowId
     * @param  string $status
     * @return string
     */
    private function runRow(string $workflowId, string $status): string
    {
        $runId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", "projectId", depth, status,'
            . ' inputs, "startedAt", "dateCreated", "dateModified", deleted) VALUES (?, ?, 1, \'n-trigger\', ?, 0, ?, ?, ?, ?, ?, false)',
            [$runId, $workflowId, $this->projectId, $status, '{}', $now, $now, $now]
        );

        return $runId;
    }

    /**
     * @param  string $workflowId
     * @return array
     */
    private function versions(string $workflowId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM workflow_versions WHERE "workflowId" = ? ORDER BY number',
            Enum::FETCH_ASSOC,
            [$workflowId]
        );
    }

    /**
     * @param  string $runId
     * @return array [workflowVersionId, workflowVersion]
     */
    private function pin(string $runId): array
    {
        $row = $this->db->fetchOne(
            'SELECT "workflowVersionId", "workflowVersion" FROM workflow_runs WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$runId]
        );

        return [$row['workflowVersionId'], (int) $row['workflowVersion']];
    }
}
