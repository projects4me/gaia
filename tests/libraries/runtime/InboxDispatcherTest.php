<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Integrations\Webhooks\WebhookInbox;
use Gaia\Libraries\Runtime\DispatchSources;
use Gaia\Libraries\Runtime\InboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ActiveTriggerNodes;
use Gaia\Libraries\Workflows\InboxRunStarter;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\RemoteRecordLinked;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Tests\Libraries\Workflows\IssueCreatingActions;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Noop;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the inbox source of the dispatcher lane (Workflows D-016) on the test database: a stored
 * webhook delivery starts one run per Active integration flow whose inbound_webhook trigger names its connection and
 * event type, acting as the connection's service user, and the row is marked processed; a delivery no flow listens to
 * is marked ignored. The trigger nodes and the workflow reader are stubs that answer only for this test's workspace
 * and workflows, so the test writes and reads only its own rows (and deletes them afterwards).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InboxDispatcherTest extends TestCase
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
     * @var string
     */
    private $connection;

    /**
     * @var string
     */
    private $serviceUser;

    /**
     * @var array[] The trigger nodes the stub returns: workflowId, nodeId, config, workspaceId
     */
    private $nodes;

    /**
     * @var array workflowId => kind, status of the workflows the stub reader knows
     */
    private $workflows;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->workspace = 'odt-ws-' . $suffix;
        $this->connection = create_guid();
        $this->serviceUser = create_guid();
        $listens = ['connection' => 'GitHub ' . $suffix, 'eventType' => 'release'];
        $this->nodes = [
            $this->node('odt-wf-a-' . $suffix, $listens),
            $this->node('odt-wf-b-' . $suffix, $listens),
            // Another event type, another connection, another workspace: none of these match a release.
            $this->node('odt-wf-c-' . $suffix, ['eventType' => 'push'] + $listens),
            $this->node('odt-wf-d-' . $suffix, ['connection' => 'Other'] + $listens),
            $this->node('odt-wf-e-' . $suffix, $listens, 'odt-ws-other-' . $suffix),
            // Listens, but is a business workflow, or not Active.
            $this->node('odt-wf-f-' . $suffix, $listens),
            $this->node('odt-wf-g-' . $suffix, $listens),
            // Listens to `crash` deliveries, and reading its workflow fails.
            $this->node('odt-wf-h-' . $suffix, ['eventType' => 'crash'] + $listens),
        ];
        $this->workflows = [];
        foreach ($this->nodes as $node) {
            $this->workflows[$node['workflowId']] = ['kind' => WorkflowKind::INTEGRATION_FLOW, 'status' => WorkflowStatus::ACTIVE];
        }
        $this->workflows['odt-wf-f-' . $suffix]['kind'] = WorkflowKind::BUSINESS;
        $this->workflows['odt-wf-g-' . $suffix]['status'] = WorkflowStatus::DISABLED;
        $this->workflows['odt-wf-h-' . $suffix]['throws'] = true;

        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, status,'
            . ' "failureStreak", "serviceUserId", "createdUser", "createdUserName", "modifiedUser", "modifiedUserName",'
            . ' "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, false)',
            [
                $this->connection, $this->workspace, 'github', '1.0.0', $listens['connection'], 'active',
                $this->serviceUser, '1', 'admin', '1', 'admin', $now, $now,
            ]
        );
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $workflows = array_keys($this->workflows);
        $marks = implode(', ', array_fill(0, count($workflows), '?'));
        $this->db->execute(
            "DELETE FROM jobs WHERE \"runId\" IN (SELECT id FROM workflow_runs WHERE \"workflowId\" IN ({$marks}))",
            $workflows
        );
        $this->db->execute("DELETE FROM run_tokens WHERE \"runId\" IN (SELECT id FROM workflow_runs WHERE \"workflowId\" IN ({$marks}))", $workflows);
        $this->db->execute("DELETE FROM workflow_runs WHERE \"workflowId\" IN ({$marks})", $workflows);
        $this->db->execute('DELETE FROM integration_inbox WHERE "connectionId" = ?', [$this->connection]);
        $this->db->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$this->connection]);
        $this->db->execute('DELETE FROM integration_connections WHERE id = ?', [$this->connection]);
        $this->db->close();
    }

    /**
     * Acceptance: a stored release delivery starts exactly one run for each of the two matching flows, pinned to the
     * matched version, acting as the connection's service user and reading the parsed event; the row is processed.
     *
     * @return void
     */
    public function testAMatchingDeliveryStartsOneRunPerMatchingFlow()
    {
        $inboxId = $this->deliver('release', 'delivery-1');

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::PROCESSED, $this->inboxStatus($inboxId));
        $runs = $this->runs();
        $this->assertSame([$this->nodes[0]['workflowId'], $this->nodes[1]['workflowId']], array_column($runs, 'workflowId'));
        foreach ($runs as $run) {
            $this->assertSame($inboxId, $run['eventId']);
            $this->assertSame(NodeKindCatalog::INBOUND_WEBHOOK, $run['eventName']);
            $this->assertSame($run['workflowId'] . '-node', $run['triggerNodeId']);
            $this->assertSame($run['workflowId'] . '-v3', $run['workflowVersionId']);
            $this->assertSame(3, (int) $run['workflowVersion']);
            $this->assertSame($this->serviceUser, $run['actingUserId']);
            $this->assertNull($run['projectId']);
            $inputs = json_decode($run['inputs'], true);
            $this->assertSame('release', $inputs['eventType']);
            $this->assertSame('delivery-1', $inputs['deliveryId']);
            $this->assertSame($this->nodes[0]['config']['connection'], $inputs['connection']);
            $this->assertSame(['action' => 'published', 'release' => ['tag_name' => 'v1.0']], $inputs['event']);
            // A row stored before deliveries named remote records (no remoteType/remoteId) has no linked record.
            $this->assertArrayHasKey('linked', $inputs);
            $this->assertNull($inputs['linked']);
            $this->assertArrayHasKey('remote', $inputs);
            $this->assertNull($inputs['remote'], 'the delivery names no remote record');
            $this->assertNull($run['entityType']);
            $this->assertNull($run['entityId']);
            $this->assertSame(1, $this->firstSteps($run['id']), 'the first step is queued');
        }
    }

    /**
     * Acceptance (Integrations D-015): a delivery about a linked remote record starts runs whose record is the linked
     * Gaia record and whose inputs carry it as `linked`, so connector_action nodes target it.
     *
     * @return void
     */
    public function testADeliveryAboutALinkedRemoteRecordGivesTheRunTheLinkedRecord()
    {
        $this->link('Issue', 'issue-local-1', 'jira.issue', '10001', 'PROJ-12');
        $inboxId = $this->deliver('release', 'delivery-linked', 'jira.issue', '10001');

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::PROCESSED, $this->inboxStatus($inboxId));
        $runs = $this->runs();
        $this->assertCount(2, $runs);
        foreach ($runs as $run) {
            $this->assertSame('Issue', $run['entityType']);
            $this->assertSame('issue-local-1', $run['entityId']);
            $inputs = json_decode($run['inputs'], true);
            $this->assertSame(['entityType' => 'Issue', 'localId' => 'issue-local-1', 'remoteKey' => 'PROJ-12'], $inputs['linked']);
            $this->assertSame([
                'connectionId' => $this->connection, 'workspaceId' => $this->workspace, 'type' => 'jira.issue',
                'id' => '10001', 'key' => null, 'url' => null,
            ], $inputs['remote'], 'the delivery\'s remote record (Integrations D-027)');
            $context = RunContext::forRun($run, ['name' => 'Flow', 'ownerId' => 'owner-1'], []);
            $this->assertSame(['type' => 'Issue', 'id' => 'issue-local-1'], $context->record(), 'connector_action steps target it');
        }
    }

    /**
     * A delivery about a remote record with no link (of that type, through this connection) starts its runs without
     * a record, `linked` null.
     *
     * @return void
     */
    public function testADeliveryAboutAnUnlinkedRemoteRecordHasNoLinkedRecord()
    {
        // Linked under another remote type and another remote id: neither is the delivery's record.
        $this->link('Issue', 'issue-local-2', 'jira.project', '10002', null);
        $this->link('Issue', 'issue-local-3', 'jira.issue', '10003', null);
        $inboxId = $this->deliver('release', 'delivery-unlinked', 'jira.issue', '10002');

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::PROCESSED, $this->inboxStatus($inboxId));
        $runs = $this->runs();
        $this->assertCount(2, $runs);
        foreach ($runs as $run) {
            $this->assertNull($run['entityType']);
            $this->assertNull($run['entityId']);
            $this->assertNull(json_decode($run['inputs'], true)['linked']);
        }
    }

    /**
     * Acceptance (Integrations D-027): the create_issue step of a run started by a delivery about an unlinked remote
     * record links the issue it creates to that record, so the next delivery about it starts its runs with `linked`
     * = the issue; a create_issue step of that later run (a repeated create) creates no second issue.
     *
     * @return void
     */
    public function testAnIssueCreatedForADeliveryIsLinkedSoTheNextDeliveryGetsIt()
    {
        $this->deliver('release', 'delivery-created', 'jira.issue', '20001');
        $this->dispatcher()->dispatchBatch(100);
        $created = $this->runs()[0];
        $fixture = new IssueCreatingActions($this->workspace, $this->serviceUser);

        $outputs = $fixture->actions->action('create_issue')->run(['subject' => 'Mirror', 'projectId' => 'project-jira'], $this->contextOf($created));

        $this->assertSame('Issue', $outputs['entityType']);
        $updatedId = $this->deliver('release', 'delivery-updated', 'jira.issue', '20001');
        $this->dispatcher()->dispatchBatch(100);
        $updated = array_values(array_filter($this->runs(), function (array $run) use ($updatedId) {
            return $run['eventId'] === $updatedId;
        }));
        $this->assertCount(2, $updated);
        foreach ($updated as $run) {
            $this->assertSame(['Issue', $outputs['entityId']], [$run['entityType'], $run['entityId']]);
            $this->assertSame(['entityType' => 'Issue', 'localId' => $outputs['entityId'], 'remoteKey' => null], json_decode($run['inputs'], true)['linked']);
        }

        try {
            $fixture->actions->action('create_issue')->run(['subject' => 'Mirror', 'projectId' => 'project-jira'], $this->contextOf($updated[0]));
            $this->fail('A second create for the linked remote record should be refused.');
        } catch (RemoteRecordLinked $linked) {
            $this->assertSame($outputs['entityId'], $linked->outputs()['linked']['localId']);
        }
        $this->assertCount(1, $fixture->records->writes, 'one issue for the remote record');
    }

    /**
     * A linked record with no remote key gives `remoteKey` null.
     *
     * @return void
     */
    public function testALinkWithoutARemoteKeyGivesANullKey()
    {
        $this->link('Milestone', 'milestone-local-1', 'jira.version', 'v-7', null);
        $this->deliver('release', 'delivery-nokey', 'jira.version', 'v-7');

        $this->dispatcher()->dispatchBatch(100);

        $inputs = json_decode($this->runs()[0]['inputs'], true);
        $this->assertSame(['entityType' => 'Milestone', 'localId' => 'milestone-local-1', 'remoteKey' => null], $inputs['linked']);
    }

    /**
     * Acceptance: the dispatcher running the same row again (its status put back to received) starts no second run.
     *
     * @return void
     */
    public function testTheSameRowDispatchedTwiceGivesOneRunPerFlow()
    {
        $inboxId = $this->deliver('release', 'delivery-2');
        $this->dispatcher()->dispatchBatch(100);
        $this->db->execute('UPDATE integration_inbox SET status = ? WHERE id = ?', [WebhookInbox::RECEIVED, $inboxId]);

        (new DispatchSources([$this->dispatcher()]))->dispatchBatch(100);

        $this->assertSame(WebhookInbox::PROCESSED, $this->inboxStatus($inboxId));
        $this->assertCount(2, $this->runs());
    }

    /**
     * Acceptance: a delivery of a type no flow listens to starts nothing and is marked ignored.
     *
     * @return void
     */
    public function testANonMatchingDeliveryIsIgnored()
    {
        $inboxId = $this->deliver('deployment_status', 'delivery-3');

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::IGNORED, $this->inboxStatus($inboxId));
        $this->assertSame([], $this->runs());
    }

    /**
     * A delivery whose connection was deleted after it was stored starts nothing and is marked ignored.
     *
     * @return void
     */
    public function testADeliveryOfADeletedConnectionIsIgnored()
    {
        $inboxId = $this->deliver('release', 'delivery-4');
        $this->db->execute('UPDATE integration_connections SET deleted = true WHERE id = ?', [$this->connection]);

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::IGNORED, $this->inboxStatus($inboxId));
        $this->assertSame([], $this->runs());
    }

    /**
     * A row whose dispatch fails is rolled back and stays received for the next wake-up, and does not hold up the
     * rows behind it.
     *
     * @return void
     */
    public function testAFailingRowStaysReceivedAndTheNextIsDispatched()
    {
        $crash = $this->deliver('crash', 'delivery-5');
        $release = $this->deliver('release', 'delivery-6');

        $this->assertSame(1, $this->dispatcher()->dispatchBatch(100));

        $this->assertSame(WebhookInbox::RECEIVED, $this->inboxStatus($crash));
        $this->assertSame(WebhookInbox::PROCESSED, $this->inboxStatus($release));
        $this->assertCount(2, $this->runs());
    }

    /**
     * A connection without its service user starts no flow: the run would act as no one.
     *
     * @return void
     */
    public function testAConnectionWithoutAServiceUserStartsNothing()
    {
        $this->db->execute('UPDATE integration_connections SET "serviceUserId" = NULL WHERE id = ?', [$this->connection]);
        $inboxId = $this->deliver('release', 'delivery-7');

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame(WebhookInbox::IGNORED, $this->inboxStatus($inboxId));
        $this->assertSame([], $this->runs());
    }

    /**
     * The steps of a run a webhook started act as the run's acting user, not the workflow's owner.
     *
     * @return void
     */
    public function testAStoredRunActsAsItsActingUser()
    {
        $workflow = ['name' => 'Flow', 'ownerId' => 'owner-1', 'createdUser' => '1'];
        $run = ['id' => 'r-1', 'workflowId' => 'wf-1', 'workflowVersion' => 1];

        $this->assertSame($this->serviceUser, RunContext::forRun($run + ['actingUserId' => $this->serviceUser], $workflow, [])->actingUserId);
        $this->assertSame('owner-1', RunContext::forRun($run + ['actingUserId' => null], $workflow, [])->actingUserId);
        $this->assertSame('owner-1', RunContext::forRun($run, $workflow, [])->actingUserId);
    }

    /**
     * The context the steps of a stored run see: an integration flow of this test's workspace.
     *
     * @param  array $run A workflow_runs row.
     * @return RunContext
     */
    private function contextOf(array $run): RunContext
    {
        $workflow = [
            'name' => 'Flow', 'ownerId' => 'owner-1', 'createdUser' => '1',
            'kind' => WorkflowKind::INTEGRATION_FLOW, 'workspaceId' => $this->workspace,
        ];

        return RunContext::forRun($run, $workflow, json_decode($run['inputs'], true));
    }

    /**
     * @return InboxDispatcher
     */
    private function dispatcher(): InboxDispatcher
    {
        $logger = new Logger('test', ['local' => new Noop()]);
        $nodes = new class ($this->nodes) extends ActiveTriggerNodes {
            private $nodes;

            public function __construct(array $nodes)
            {
                $this->nodes = $nodes;
            }

            public function ofKind($kind, ?string $workflowId = null, ?string $workspaceId = null)
            {
                return $kind === NodeKindCatalog::INBOUND_WEBHOOK ? $this->nodes : [];
            }
        };
        $graph = new class ($this->workflows) extends WorkflowGraphReader {
            private $workflows;

            public function __construct(array $workflows)
            {
                $this->workflows = $workflows;
            }

            public function workflow($workflowId)
            {
                if (!isset($this->workflows[$workflowId])) {
                    return null;
                }
                if (!empty($this->workflows[$workflowId]['throws'])) {
                    throw new \RuntimeException('workflow unreadable');
                }

                return $this->workflows[$workflowId] + [
                    'id' => $workflowId,
                    'name' => 'Inbox test',
                    'version' => 3,
                    'ownerId' => null,
                    'createdUser' => '1',
                    'scope' => [],
                ];
            }
        };
        $jobs = new PostgresJobQueue($this->db, new RuntimeConfig());

        return new InboxDispatcher($this->db, new InboxRunStarter($this->db, $jobs, $logger, $nodes, $graph), $logger);
    }

    /**
     * @param  string      $workflowId
     * @param  array       $config
     * @param  string|null $workspaceId This test's workspace when null
     * @return array
     */
    private function node(string $workflowId, array $config, ?string $workspaceId = null): array
    {
        return [
            'workflowId' => $workflowId,
            'nodeId' => $workflowId . '-node',
            'config' => $config,
            'scope' => [],
            'workspaceId' => $workspaceId ?? $this->workspace,
            'versionId' => $workflowId . '-v3',
            'versionNumber' => 3,
        ];
    }

    /**
     * Store a delivery for this test's connection, as the webhook endpoint does.
     *
     * Without a remote reference the row is written as rows were before deliveries named remote records: the
     * remoteType and remoteId columns are left out.
     *
     * @param  string      $eventType
     * @param  string      $deliveryId
     * @param  string|null $remoteType
     * @param  string|null $remoteId
     * @return string The inbox row's id
     */
    private function deliver(string $eventType, string $deliveryId, ?string $remoteType = null, ?string $remoteId = null): string
    {
        $id = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        if ($remoteType !== null) {
            $this->db->execute(
                'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
                . ' "remoteType", "remoteId", status, "receivedAt", "dateCreated", "dateModified", deleted)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, false)',
                [
                    $id, $this->connection, $this->workspace, $deliveryId, $eventType, json_encode(['id' => $remoteId]),
                    $remoteType, $remoteId, WebhookInbox::RECEIVED, $now, $now, $now,
                ]
            );

            return $id;
        }
        $this->db->execute(
            'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload, status,'
            . ' "receivedAt", "dateCreated", "dateModified", deleted) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, false)',
            [
                $id, $this->connection, $this->workspace, $deliveryId, $eventType,
                json_encode(['action' => 'published', 'release' => ['tag_name' => 'v1.0']]),
                WebhookInbox::RECEIVED, $now, $now, $now,
            ]
        );

        return $id;
    }

    /**
     * Link a Gaia record to a remote record through this test's connection.
     *
     * @param  string      $entityType
     * @param  string      $localId
     * @param  string      $remoteType
     * @param  string      $remoteId
     * @param  string|null $remoteKey
     * @return void
     */
    private function link(string $entityType, string $localId, string $remoteType, string $remoteId, ?string $remoteKey): void
    {
        (new LinkStore($this->db))->link($this->connection, $this->workspace, $entityType, $localId, $remoteType, $remoteId, $remoteKey);
    }

    /**
     * @param  string $inboxId
     * @return string
     */
    private function inboxStatus(string $inboxId): string
    {
        return (string) $this->db->fetchOne(
            'SELECT status FROM integration_inbox WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$inboxId]
        )['status'];
    }

    /**
     * The runs of this test's workflows, by workflow id.
     *
     * @return array[]
     */
    private function runs(): array
    {
        $workflows = array_keys($this->workflows);

        return $this->db->fetchAll(
            'SELECT * FROM workflow_runs WHERE "workflowId" IN (' . implode(', ', array_fill(0, count($workflows), '?'))
            . ') ORDER BY "workflowId"',
            Enum::FETCH_ASSOC,
            $workflows
        );
    }

    /**
     * @param  string $runId
     * @return int The run's queued first-step jobs
     */
    private function firstSteps(string $runId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) AS steps FROM jobs WHERE "runId" = ? AND kind = ?',
            Enum::FETCH_ASSOC,
            [$runId, 'workflow.step']
        )['steps'];
    }
}
