<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\LoopGuard;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;
use function Gaia\Libraries\Utils\create_guid;

/**
 * Workflows D-003 against the migrated test database, inside a transaction rolled back after each test: a workflow
 * row written without the cascade settings, as every workflow from before them was, takes the column defaults, so it
 * still allows triggers from workflows and a run's change still starts it.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowCascadeDefaultsTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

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
        $user = $this->db->fetchOne('SELECT id FROM users ORDER BY id LIMIT 1', Enum::FETCH_ASSOC);
        if (!$user) {
            $this->markTestSkipped('The test database needs a user.');
        }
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
    public function testAWorkflowFromBeforeTheSettingsStillCascades()
    {
        $workflowId = create_guid();
        $this->db->execute(
            'INSERT INTO workflows (id, name, status, version, deleted, "createdUser", "createdUserName",'
            . ' "modifiedUser", "modifiedUserName", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, \'Active\', 1, false, ?, \'Test\', ?, \'Test\', now(), now())',
            [$workflowId, 'Cascade test ' . $workflowId, $this->userId, $this->userId]
        );

        $workflow = (new WorkflowGraphReader())->workflow($workflowId);

        $this->assertTrue($workflow['allowWorkflowTriggers']);
        $this->assertSame(0, $workflow['selfTriggerLimit']);
        $byAnotherRun = [LoopGuard::KEY => ['id' => 'run-0', 'chain' => ['run-0'], 'workflowIds' => ['wf-other'], 'depth' => 1]];
        $this->assertNull((new LoopGuard())->refusal($workflow, $byAnotherRun));
    }
}
