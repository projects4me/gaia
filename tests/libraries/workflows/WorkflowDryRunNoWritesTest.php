<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\WorkflowDryRun;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Database test for WorkflowDryRun with Gaia's real actions: dry runs of a linear workflow, a split and join, an
 * 'Ask a user' step with a chosen outcome and a sub-process, against a real issue, write no row in any table
 * (pg_stat_xact_user_tables counts the transaction's inserts, updates and deletes in every table).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunNoWritesTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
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

    public function testDryRunsWriteNoRowAnywhere()
    {
        $issue = $this->db->fetchOne(
            'SELECT id, "projectId", subject FROM issues WHERE deleted = 0 AND "projectId" IS NOT NULL LIMIT 1',
            Enum::FETCH_ASSOC
        );
        if (!$issue) {
            $this->markTestSkipped('The test database has no issue.');
        }
        $payload = [
            'eventName' => 'issue.modified',
            'eventId' => 'event-1',
            'projectId' => $issue['projectId'],
            'resource' => ['type' => 'issue', 'id' => $issue['id']],
        ];
        $drafts = new InMemoryWorkflowDrafts();
        $versions = new InMemoryWorkflowVersions();
        $scope = [$issue['projectId']];
        $drafts->put('wf-called', [], [], 'Active', $scope);
        $versions->publish('wf-called', [
            InMemoryWorkflowDrafts::node('called', 'trigger', 'called', [
                'inputs' => ['title'], 'outputs' => ['title' => '{inputs.title}'],
            ]),
            InMemoryWorkflowDrafts::node('rename', 'action', 'set_field', ['field' => 'subject', 'value' => '{inputs.title}']),
            InMemoryWorkflowDrafts::node('end', 'action', 'end'),
        ], [
            InMemoryWorkflowDrafts::edge(['called', 'next', 'rename']),
            InMemoryWorkflowDrafts::edge(['rename', 'next', 'end']),
        ]);
        $drafts->put('wf-linear', [
            InMemoryWorkflowDrafts::node('trigger', 'trigger', 'issue.modified'),
            InMemoryWorkflowDrafts::node('rename', 'action', 'set_field', ['field' => 'subject', 'value' => 'Dry run']),
            InMemoryWorkflowDrafts::node('end', 'action', 'end'),
        ], [['trigger', 'next', 'rename'], ['rename', 'next', 'end']], 'Draft', $scope);
        $drafts->put('wf-flow', [
            InMemoryWorkflowDrafts::node('trigger', 'trigger', 'issue.modified'),
            InMemoryWorkflowDrafts::node('split', 'flow', 'parallel_split'),
            InMemoryWorkflowDrafts::node('rename', 'action', 'set_field', ['field' => 'subject', 'value' => 'Dry run']),
            InMemoryWorkflowDrafts::node('ask', 'actor', 'ask_user', ['userId' => 'user-1', 'question' => 'Ready?']),
            InMemoryWorkflowDrafts::node('join', 'flow', 'join', ['mode' => 'all']),
            InMemoryWorkflowDrafts::node('call', 'flow', 'sub_process', [
                'workflowId' => 'wf-called', 'inputs' => ['title' => 'Called {step.reply}'],
            ]),
            InMemoryWorkflowDrafts::node('end', 'action', 'end'),
        ], [
            ['trigger', 'next', 'split'],
            ['split', 'out', 'rename'],
            ['split', 'out', 'ask'],
            ['rename', 'next', 'join'],
            ['ask', 'replied', 'join'],
            ['join', 'done', 'call'],
            ['call', 'done', 'end'],
        ], 'Draft', $scope);
        $dryRun = new WorkflowDryRun($drafts, $versions, null, new RuntimeConfig(), 100);
        $before = $this->writes();

        $linear = $dryRun->run('wf-linear', null, $payload);
        $flow = $dryRun->run('wf-flow', null, $payload, null, [
            'ask' => ['port' => 'replied', 'outputs' => ['reply' => 'yes']],
        ]);

        $this->assertSame($before, $this->writes(), 'A dry run wrote rows.');
        $this->assertSame('completed', $linear['status'], (string) $linear['error']);
        $this->assertSame(
            ['subject' => ['before' => $issue['subject'], 'after' => 'Dry run']],
            $linear['steps'][1]['effect']['change']['fields']
        );
        $this->assertSame('completed', $flow['status'], (string) $flow['error']);
        $this->assertSame(['trigger', 'split', 'rename', 'ask', 'join', 'call', 'end'], $flow['path']);
        $call = $flow['steps'][6];
        $this->assertSame('call', $call['nodeId']);
        $this->assertSame(['title' => 'Called yes'], $call['outputs']);
        $this->assertSame(
            ['subject' => ['before' => $issue['subject'], 'after' => 'Called yes']],
            $call['effect']['run']['steps'][1]['effect']['change']['fields']
        );

        // The probe sees a write: the assertion above would catch one.
        $this->db->execute('UPDATE issues SET subject = subject WHERE id = ?', [$issue['id']]);
        $this->assertGreaterThan($before, $this->writes());
    }

    /**
     * The rows the transaction inserted, updated or deleted so far, over every table.
     *
     * @return int
     */
    private function writes()
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(n_tup_ins + n_tup_upd + n_tup_del), 0) AS writes FROM pg_stat_xact_user_tables',
            Enum::FETCH_ASSOC
        );

        return (int) $row['writes'];
    }
}
