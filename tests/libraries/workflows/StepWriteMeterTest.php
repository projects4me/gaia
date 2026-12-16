<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\StepWriteMeter;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Tests that the write meter counts the rows a transaction writes (Workflows D-013): none for a step that only reads,
 * each insert and update for one that writes, and nothing outside a transaction.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepWriteMeterTest extends TestCase
{
    private $db;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
    }

    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    public function testAReadingStepWritesNothing()
    {
        $meter = new StepWriteMeter();
        $this->db->begin();
        $before = $meter->written();
        $this->db->fetchOne('SELECT 1');

        $this->assertSame(0, $meter->since($before));
    }

    public function testAnInsertAndAnUpdateCountAsTwoWrites()
    {
        $meter = new StepWriteMeter();
        $this->db->begin();
        $before = $meter->written();
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", status, "dateCreated")'
            . ' VALUES (?, ?, 1, ?, ?, now())',
            [$id, 'meter-test', 'n', 'running']
        );
        $this->db->execute('UPDATE workflow_runs SET status = ? WHERE id = ?', ['completed', $id]);

        $this->assertSame(2, $meter->since($before));
    }

    public function testNothingIsCountedOutsideATransaction()
    {
        $meter = new StepWriteMeter();

        $this->assertNull($meter->written());
        $this->assertNull($meter->since(null));
    }
}
