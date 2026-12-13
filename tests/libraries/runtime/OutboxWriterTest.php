<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Events\EventRegistry;
use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Runtime\OutboxWriter;
use Phalcon\Db\Enum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests OutboxWriter against the test database: it appends one row with every
 * column inside the caller's transaction, refuses unknown event names and
 * calls without a transaction, and leaves neither a row nor a notification
 * behind when the caller rolls back.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboxWriterTest extends TestCase
{
    private const RESOURCE = 'outboxtest-issue-1';
    private const PROJECT = 'outboxtest-project-1';
    private const WORKSPACE = 'outboxtest-workspace-1';
    private const TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    /**
     * @var \PDO|null A second connection that listens on the runtime channel.
     */
    private $listener;

    protected function setUp(): void
    {
        $this->purge();
        $this->listener = $this->listen();
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        while ($db->isUnderTransaction()) {
            $db->rollback();
        }
        $this->purge();
        if ($this->listener !== null) {
            $this->listener->exec('UNLISTEN *');
            $this->listener = null;
        }
    }

    public function testItWritesOneRowWithEveryColumn(): void
    {
        $db = $this->db();
        $origin = new EventOrigin(EventOrigin::TYPE_RUN, 'outboxtest-run-2', ['outboxtest-run-1', 'outboxtest-run-2'], 2);
        $payload = [
            'eventId' => 'outboxtest-event-1',
            'eventName' => 'issue.created',
            'projectId' => self::PROJECT,
            'issue' => ['id' => self::RESOURCE, 'subject' => 'Ünïcode / slash'],
        ];

        $db->begin();
        $eventId = $this->writer()->append('issue.created', $this->record(), $payload, $origin);
        $row = $this->row($eventId);
        $db->rollback();

        $this->assertSame('outboxtest-event-1', $eventId);
        $this->assertIsArray($row);
        $this->assertNotEmpty($row['id']);
        $this->assertNotSame($eventId, $row['id']);
        $this->assertSame('issue.created', $row['eventName']);
        $this->assertSame(self::WORKSPACE, $row['workspaceId']);
        $this->assertSame(self::PROJECT, $row['projectId']);
        $this->assertSame('OutboxTestIssue', $row['resourceType']);
        $this->assertSame(self::RESOURCE, $row['resourceId']);
        $this->assertSame($payload, json_decode($row['payload'], true));
        $this->assertSame(
            ['type' => 'run', 'id' => 'outboxtest-run-2', 'chain' => ['outboxtest-run-1', 'outboxtest-run-2'], 'depth' => 2],
            json_decode($row['origin'], true)
        );
        $this->assertSame(self::TRACEPARENT, $row['traceparent']);
        $this->assertNotEmpty($row['createdAt']);
        $this->assertNull($row['dispatchedAt']);
    }

    public function testItGivesTheEventAnIdWhenThePayloadHasNone(): void
    {
        $db = $this->db();
        $db->begin();
        $eventId = (new OutboxWriter($db, $this->registry(), null, static function () {
            return null;
        }))->append('issue.created', $this->record(), ['projectId' => self::PROJECT], EventOrigin::person('outboxtest-user'));
        $row = $this->row($eventId);
        $db->rollback();

        $this->assertNotSame('', $eventId);
        $this->assertSame($eventId, json_decode($row['payload'], true)['eventId']);
        $this->assertNull($row['traceparent']);
    }

    public function testAnUnknownEventNameIsRefused(): void
    {
        $db = $this->db();
        $db->begin();
        try {
            $this->writer()->append('issue.exploded', $this->record(), [], EventOrigin::person('outboxtest-user'));
            $this->fail('An unknown event name was written.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('issue.exploded', $e->getMessage());
        }
        $this->assertSame(0, $this->rowCount());
        $db->rollback();
    }

    public function testItRefusesToWriteOutsideATransaction(): void
    {
        $this->expectException(\LogicException::class);

        $this->writer()->append('issue.created', $this->record(), [], EventOrigin::person('outboxtest-user'));
    }

    public function testItNeverEndsTheCallersTransaction(): void
    {
        $db = $this->db();
        $db->begin();
        $this->writer()->append('issue.created', $this->record(), [], EventOrigin::person('outboxtest-user'));

        $this->assertTrue($db->isUnderTransaction());
        $db->rollback();
    }

    public function testARollbackLeavesNoRowAndNoNotification(): void
    {
        $db = $this->db();
        $db->begin();
        $this->writer()->append('issue.created', $this->record(), [], EventOrigin::person('outboxtest-user'));
        $db->rollback();

        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->notifications());
    }

    public function testACommitDeliversTheDispatcherNotification(): void
    {
        $db = $this->db();
        $db->begin();
        $this->writer()->append('issue.created', $this->record(), [], EventOrigin::person('outboxtest-user'));
        $this->assertSame([], $this->notifications(), 'Postgres delivered the notification before the commit.');
        $db->commit();

        $this->assertSame(1, $this->rowCount());
        $this->assertContains(OutboxWriter::DISPATCHER, $this->notifications());
    }

    public function testAppendingTheSameEventIdTwiceWritesOneRowAndKeepsTheTransaction(): void
    {
        $db = $this->db();
        $db->begin();
        $payload = ['eventId' => 'outboxtest-event-2'];
        $first = $this->writer()->append('issue.created', $this->record(), $payload, EventOrigin::person('outboxtest-user'));
        $second = $this->writer()->append('issue.created', $this->record(), $payload, EventOrigin::person('outboxtest-user'));
        $db->commit();

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->rowCount());
        $this->assertSame([OutboxWriter::DISPATCHER], $this->notifications());
    }

    /**
     * @param mixed $eventId
     */
    #[DataProvider('malformedEventIds')]
    public function testAMalformedEventIdIsRefusedNotReplaced($eventId): void
    {
        $db = $this->db();
        $db->begin();
        try {
            $this->writer()->append('issue.created', $this->record(), ['eventId' => $eventId], EventOrigin::person('outboxtest-user'));
            $this->fail('A malformed eventId was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('eventId', $e->getMessage());
        }
        $this->assertSame(0, $this->rowCount());
        $db->rollback();
    }

    /**
     * @return array
     */
    public static function malformedEventIds(): array
    {
        return [
            'empty' => [''],
            'too long' => [str_repeat('a', 37)],
            'padded' => [' outboxtest-event '],
            'not a string' => [42],
        ];
    }

    public function testConflictingProjectIdsAreRefused(): void
    {
        $db = $this->db();
        $db->begin();
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->writer()->append('issue.created', $this->record(), ['projectId' => 'outboxtest-project-2'], EventOrigin::person('outboxtest-user'));
        } finally {
            $this->assertSame(0, $this->rowCount());
        }
    }

    public function testAUserScopeIsNotAProject(): void
    {
        $record = $this->record();
        $record->projectId = null;
        $record->workspaceId = null;
        $db = $this->db();
        $db->begin();
        $eventId = $this->writer()->append('issue.created', $record, ['projectId' => 'user:outboxtest-user'], EventOrigin::person('outboxtest-user'));
        $row = $this->row($eventId);
        $db->rollback();

        $this->assertNull($row['projectId']);
        $this->assertNull($row['workspaceId']);
    }

    public function testTheWorkspaceComesFromTheProjectWhenTheRecordHasNone(): void
    {
        $project = $this->db()->fetchOne(
            'SELECT id, "workspaceId" FROM projects WHERE "workspaceId" IS NOT NULL LIMIT 1',
            Enum::FETCH_ASSOC
        );
        if (!is_array($project)) {
            $this->markTestSkipped('The test database has no project with a workspace.');
        }
        $record = $this->record();
        $record->projectId = $project['id'];
        $record->workspaceId = null;
        $db = $this->db();
        $db->begin();
        $eventId = $this->writer()->append('issue.created', $record, [], EventOrigin::person('outboxtest-user'));
        $row = $this->row($eventId);
        $db->rollback();

        $this->assertSame($project['id'], $row['projectId']);
        $this->assertSame($project['workspaceId'], $row['workspaceId']);
    }

    public function testAFailingTraceNeverFailsTheWrite(): void
    {
        $db = $this->db();
        $db->begin();
        $eventId = (new OutboxWriter($db, $this->registry(), null, static function () {
            throw new \RuntimeException('telemetry is down');
        }))->append('issue.created', $this->record(), [], EventOrigin::person('outboxtest-user'));
        $row = $this->row($eventId);
        $db->rollback();

        $this->assertIsArray($row);
        $this->assertNull($row['traceparent']);
    }

    /**
     * @return OutboxWriter
     */
    private function writer(): OutboxWriter
    {
        return new OutboxWriter($this->db(), $this->registry(), null, static function () {
            return self::TRACEPARENT;
        });
    }

    /**
     * @return EventRegistry
     */
    private function registry(): EventRegistry
    {
        return new EventRegistry([
            'issue.created' => [
                'description' => 'Issue created.',
                'scopes' => ['project'],
                'channels' => ['workflow'],
                'enabled' => true,
            ],
        ]);
    }

    /**
     * @return OutboxTestIssue
     */
    private function record(): OutboxTestIssue
    {
        $record = new OutboxTestIssue();
        $record->id = self::RESOURCE;
        $record->projectId = self::PROJECT;
        $record->workspaceId = self::WORKSPACE;

        return $record;
    }

    /**
     * @param  string $eventId
     * @return array|false
     */
    private function row(string $eventId)
    {
        return $this->db()->fetchOne('SELECT * FROM outbox WHERE "eventId" = ?', Enum::FETCH_ASSOC, [$eventId]);
    }

    /**
     * @return int Rows of this test's resource.
     */
    private function rowCount(): int
    {
        $row = $this->db()->fetchOne(
            'SELECT COUNT(*) AS total FROM outbox WHERE "resourceId" = ?',
            Enum::FETCH_ASSOC,
            [self::RESOURCE]
        );

        return (int) $row['total'];
    }

    /**
     * The payloads delivered to the listener on the runtime channel so far.
     *
     * @return string[]
     */
    private function notifications(): array
    {
        $payloads = [];
        while (($notification = $this->listener->getNotify(\PDO::FETCH_ASSOC, 200)) !== false) {
            if ($notification['message'] === OutboxWriter::CHANNEL) {
                $payloads[] = $notification['payload'];
            }
        }

        return $payloads;
    }

    /**
     * A second connection to the test database, listening on the runtime channel.
     *
     * @return \Pdo\Pgsql
     */
    private function listen(): \Pdo\Pgsql
    {
        $descriptor = $this->db()->getDescriptor();
        $dsn = 'pgsql:host=' . $descriptor['host'] . ';dbname=' . $descriptor['dbname']
            . (empty($descriptor['port']) ? '' : ';port=' . $descriptor['port']);
        $listener = \PDO::connect($dsn, $descriptor['username'] ?? null, $descriptor['password'] ?? null);
        $listener->exec('LISTEN ' . OutboxWriter::CHANNEL);

        return $listener;
    }

    private function purge(): void
    {
        $this->db()->execute('DELETE FROM outbox WHERE "resourceId" = ?', [self::RESOURCE]);
    }

    private function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}

/**
 * A stand-in record: a saved model with its project and workspace.
 */
class OutboxTestIssue
{
    /**
     * @var string
     */
    public $id;

    /**
     * @var string
     */
    public $projectId;

    /**
     * @var string
     */
    public $workspaceId;
}
