<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Utils\TransactionalSave;

use Gaia\Libraries\Utils\TransactionalSave;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowTriggersComponent;
use Phalcon\Db\Enum;
use Phalcon\Events\Event;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * A stand-in for the Issue model (the trigger catalog reads the short class
 * name): its save writes a row of the probe table on the shared connection.
 */
#[\AllowDynamicProperties]
class Issue
{
    /**
     * @var bool What save() answers after writing.
     */
    public $saves = true;

    /**
     * @return \Phalcon\Db\Adapter\AdapterInterface
     */
    public function getWriteConnection()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }

    /**
     * @return bool
     */
    public function save()
    {
        $this->getWriteConnection()->execute('INSERT INTO transactional_save_probe (id) VALUES (?)', [$this->id]);

        return $this->saves;
    }
}

/**
 * Integration test on the test database for the request path of Runtime D-009:
 * a person's write and the outbox rows of its trigger events (written by
 * WorkflowTriggersComponent inside the save) commit together, and a write
 * that rolls back leaves no outbox row. The test deletes its own rows.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransactionalSaveTest extends TestCase
{
    /**
     * @var string|null
     */
    private $projectId;

    /**
     * @var string[] Record ids this test wrote.
     */
    private $ids = [];

    protected function setUp(): void
    {
        $project = $this->db()->fetchOne(
            'SELECT id FROM projects WHERE "workspaceId" IS NOT NULL AND deleted = 0 LIMIT 1',
            Enum::FETCH_ASSOC
        );
        if (!is_array($project)) {
            $this->markTestSkipped('The test database has no project with a workspace.');
        }
        $this->projectId = $project['id'];
        $this->db()->execute('CREATE TEMPORARY TABLE IF NOT EXISTS transactional_save_probe (id varchar(36))');
        $GLOBALS['currentUser'] = (object) ['id' => 'transactional-save-user', 'name' => 'Ada'];
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        while ($db->isUnderTransaction()) {
            $db->rollback();
        }
        foreach ($this->ids as $id) {
            $db->execute('DELETE FROM outbox WHERE "resourceId" = ?', [$id]);
        }
        $db->execute('DROP TABLE IF EXISTS transactional_save_probe');
        unset($GLOBALS['currentUser']);
    }

    public function testASavedWriteCommitsWithItsOutboxRow(): void
    {
        $issue = $this->issue();

        $saved = (new TransactionalSave())->save($issue, null, $this->triggers());

        $this->assertTrue($saved);
        $this->assertFalse($this->db()->isUnderTransaction());
        $this->assertTrue($this->written($issue));
        $rows = $this->outboxRows($issue);
        $this->assertSame(['issue.created'], array_column($rows, 'eventName'));
        $this->assertSame(
            ['type' => 'person', 'id' => 'transactional-save-user', 'chain' => [], 'depth' => 0],
            json_decode($rows[0]['origin'], true)
        );
        $this->assertNull($rows[0]['dispatchedAt'], 'the request leaves the run to the dispatcher lane');
    }

    public function testAWriteThatRollsBackAfterTheOutboxRowLeavesNoRow(): void
    {
        $issue = $this->issue();
        $triggers = $this->triggers();

        try {
            (new TransactionalSave())->save($issue, null, function ($model) use ($triggers) {
                $triggers($model);
                throw new \RuntimeException('a later listener failed');
            });
            $this->fail('The failure should reach the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('a later listener failed', $e->getMessage());
        }

        $this->assertFalse($this->db()->isUnderTransaction());
        $this->assertFalse($this->written($issue));
        $this->assertSame([], $this->outboxRows($issue));
    }

    public function testAFailedSaveRollsBackAndWritesNoOutboxRow(): void
    {
        $issue = $this->issue();
        $issue->saves = false;

        $this->assertFalse((new TransactionalSave())->save($issue, null, $this->triggers()));

        $this->assertFalse($this->written($issue));
        $this->assertSame([], $this->outboxRows($issue));
    }

    public function testInsideACallersTransactionItJoinsIt(): void
    {
        $issue = $this->issue();
        $db = $this->db();
        $db->begin();

        $this->assertTrue((new TransactionalSave())->save($issue, null, $this->triggers()));
        $this->assertTrue($db->isUnderTransaction(), 'the caller commits');
        $this->assertCount(1, $this->outboxRows($issue));
        $db->rollback();

        $this->assertFalse($this->written($issue));
        $this->assertSame([], $this->outboxRows($issue));
    }

    /**
     * What RestController fires inside the save: the component's create hook.
     *
     * @return callable
     */
    private function triggers(): callable
    {
        $component = new WorkflowTriggersComponent();

        return function ($model) use ($component) {
            $component->afterCreateInTransaction(new Event('rest:afterCreateInTransaction', $this), null, $model);
        };
    }

    /**
     * @return Issue
     */
    private function issue(): Issue
    {
        $issue = new Issue();
        $issue->id = create_guid();
        $issue->projectId = $this->projectId;
        $issue->subject = 'Transactional save';
        $this->ids[] = $issue->id;

        return $issue;
    }

    /**
     * @param  Issue $issue
     * @return bool
     */
    private function written(Issue $issue): bool
    {
        return is_array($this->db()->fetchOne(
            'SELECT id FROM transactional_save_probe WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$issue->id]
        ));
    }

    /**
     * @param  Issue $issue
     * @return array[]
     */
    private function outboxRows(Issue $issue): array
    {
        return $this->db()->fetchAll(
            'SELECT "eventName", origin, "dispatchedAt" FROM outbox WHERE "resourceId" = ? ORDER BY "createdAt"',
            Enum::FETCH_ASSOC,
            [$issue->id]
        );
    }

    /**
     * @return \Phalcon\Db\Adapter\AdapterInterface
     */
    private function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
