<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Workflows\RemoteRecordLinked;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\RunRemoteRecordLinks;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests of Integrations D-027: the create_issue step of a run about a remote record links the issue it
 * creates to that record, and refuses a remote record already linked, on the real integration_links table.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CreateIssueRemoteLinkTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $workspace;

    /**
     * @var string[] Connection ids this test made.
     */
    private $connections = [];

    /**
     * @var IssueCreatingActions
     */
    private $fixture;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->workspace = 'odt-ws-' . substr(md5(uniqid('', true)), 0, 12);
        $this->fixture = new IssueCreatingActions($this->workspace);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $this->db->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$connection]);
            $this->db->execute('DELETE FROM integration_connections WHERE id = ?', [$connection]);
        }
    }

    /**
     * Acceptance: a Jira issue.created run creates the issue and links it to the Jira issue, with the remote record
     * in the step's outputs.
     *
     * @return void
     */
    public function testARunAboutARemoteRecordCreatesTheIssueAndItsLink()
    {
        $connection = $this->connection($this->workspace);

        $outputs = $this->createIssue($this->context($this->remote($connection, '10001')));

        $this->assertCount(1, $this->fixture->records->writes);
        $this->assertSame('Issue', $outputs['entityType']);
        $this->assertSame(['type' => 'jira.issue', 'id' => '10001'], $outputs['remote']);
        $link = (new LinkStore($this->db))->findByRemote($connection, 'jira.issue', '10001');
        $this->assertSame(
            ['Issue', $outputs['entityId'], $this->workspace, null, null],
            [$link['entityType'], $link['localId'], $link['workspaceId'], $link['remoteKey'], $link['remoteUrl']]
        );
    }

    /**
     * Acceptance: a repeated issue.created for a remote record already linked creates no second issue; the step
     * fails non_retryable, naming the linked record.
     *
     * @return void
     */
    public function testARemoteRecordAlreadyLinkedCreatesNothingAndNamesTheLinkedRecord()
    {
        $connection = $this->connection($this->workspace);
        (new LinkStore($this->db))->link($connection, $this->workspace, 'Issue', 'issue-first', 'jira.issue', '10002');

        try {
            $this->createIssue($this->context($this->remote($connection, '10002')));
            $this->fail('The step should refuse the linked remote record.');
        } catch (RemoteRecordLinked $linked) {
            $this->assertSame([
                'linked' => ['entityType' => 'Issue', 'localId' => 'issue-first', 'remoteType' => 'jira.issue', 'remoteId' => '10002'],
            ], $linked->outputs());
        }
        $this->assertSame([], $this->fixture->records->writes, 'no issue is created');
    }

    /**
     * A concurrent step that linked the remote record between the check and the link (a LinkConflict) is refused
     * the same way, naming the record that won.
     *
     * @return void
     */
    public function testALinkConflictAfterTheCheckIsRefusedAndNamesTheLinkedRecord()
    {
        $links = new RunRemoteRecordLinks($this->db);
        $remote = $links->remote($this->context($this->remote($this->connection($this->workspace), '10004')));
        $links->refuseLinked($remote);
        (new LinkStore($this->db))->link(
            $remote['connectionId'],
            $this->workspace,
            'Issue',
            'issue-winner',
            'jira.issue',
            '10004'
        );

        try {
            $links->link($remote, 'Issue', 'issue-loser');
            $this->fail('The link should be refused.');
        } catch (RemoteRecordLinked $linked) {
            $this->assertSame([
                'linked' => ['entityType' => 'Issue', 'localId' => 'issue-winner', 'remoteType' => 'jira.issue', 'remoteId' => '10004'],
            ], $linked->outputs());
        }
    }

    /**
     * A remote input that is not an object fails the step as malformed.
     *
     * @return void
     */
    public function testARemoteInputThatIsNotAnObjectIsRefused()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage("The run's remote record is malformed.");

        $this->createIssue($this->context('10005'));
    }

    /**
     * A remote record on a connection of another workspace, or on a deleted connection, is refused before anything
     * is created: a run cannot link through a connection its flow does not own.
     *
     * @return void
     */
    public function testARemoteRecordOnAConnectionOutsideTheFlowsWorkspaceIsRefused()
    {
        $foreign = $this->connection('odt-ws-other-' . substr(md5(uniqid('', true)), 0, 12));
        $deleted = $this->connection($this->workspace, true);
        $claimed = ['workspaceId' => $this->workspace] + $this->remote($foreign, '10003');

        foreach ([$claimed, $this->remote($deleted, '10003')] as $remote) {
            try {
                $this->createIssue($this->context($remote));
                $this->fail('The step should refuse the connection.');
            } catch (WorkflowStepException $refused) {
                $this->assertSame("The run's remote record is not on a connection of the flow's workspace.", $refused->getMessage());
            }
        }
        $this->assertSame([], $this->fixture->records->writes);
    }

    /**
     * A malformed remote record (no id) fails the step clearly.
     *
     * @return void
     */
    public function testARemoteRecordWithoutAnIdIsRefused()
    {
        $remote = $this->remote($this->connection($this->workspace), '');

        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage("The run's remote record has no id.");

        $this->createIssue($this->context($remote));
    }

    /**
     * Acceptance: a run without a remote record (a record event's, or a delivery that names none) creates the issue
     * as before and links nothing; so does a business workflow's run, which never reads a remote record.
     *
     * @return void
     */
    public function testARunWithoutARemoteRecordOrOutsideAnIntegrationFlowLinksNothing()
    {
        $connection = $this->connection($this->workspace);

        $plain = $this->createIssue($this->context(null));
        $business = $this->createIssue($this->context($this->remote($connection, '10004'), WorkflowKind::BUSINESS));

        $this->assertCount(2, $this->fixture->records->writes);
        $this->assertArrayNotHasKey('remote', $plain);
        $this->assertArrayNotHasKey('remote', $business);
        $this->assertNull((new LinkStore($this->db))->findByRemote($connection, 'jira.issue', '10004'));
    }

    /**
     * @param  RunContext $context
     * @return array The step's outputs.
     */
    private function createIssue(RunContext $context)
    {
        return $this->fixture->actions->action('create_issue')->run(
            ['subject' => 'Jira {event.key}', 'projectId' => 'project-jira'],
            $context
        );
    }

    /**
     * An inbound_webhook run of an integration flow in this test's workspace.
     *
     * @param  mixed      $remote
     * @param  string     $kind
     * @return RunContext
     */
    private function context($remote, $kind = WorkflowKind::INTEGRATION_FLOW)
    {
        return new RunContext(
            'run-1',
            ['id' => 'wf-1', 'name' => 'Jira in', 'version' => 1, 'kind' => $kind, 'workspaceId' => $this->workspace],
            'user-service',
            ['eventName' => 'inbound_webhook', 'event' => ['key' => 'PROJ-1'], 'linked' => null, 'remote' => $remote]
        );
    }

    /**
     * @param  string $connectionId
     * @param  string $remoteId
     * @return array The run's `remote` input, as InboxRunStarter gives it.
     */
    private function remote($connectionId, $remoteId)
    {
        $workspace = (string) $this->db->fetchOne(
            'SELECT "workspaceId" FROM integration_connections WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$connectionId]
        )['workspaceId'];

        return [
            'connectionId' => $connectionId,
            'workspaceId' => $workspace,
            'type' => 'jira.issue',
            'id' => $remoteId,
            'key' => null,
            'url' => null,
        ];
    }

    /**
     * @param  string $workspaceId
     * @param  bool   $deleted
     * @return string The connection's id
     */
    private function connection($workspaceId, $deleted = false)
    {
        $id = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, status,'
            . ' "failureStreak", "serviceUserId", "createdUser", "createdUserName", "modifiedUser", "modifiedUserName",'
            . ' "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $workspaceId, 'jira', '1', 'Jira ' . $id, 'active', 'user-service', '1', 'admin', '1', 'admin',
                $now, $now, $deleted ? 'true' : 'false',
            ]
        );
        $this->connections[] = $id;

        return $id;
    }
}
