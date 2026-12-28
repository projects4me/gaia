<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Links\LinkConflict;
use Gaia\Libraries\Integrations\Links\LinkStore;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The links between Gaia records and remote records (Integrations D-013), against the database.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LinkStoreTest extends TestCase
{
    private const WORKSPACE = 'link-store-test-workspace';

    private AdapterInterface $db;
    private LinkStore $links;
    private string $connectionId;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->links = new LinkStore($this->db);
        $this->connectionId = create_guid();
    }

    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->db->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$this->connectionId]);
    }

    public function testALinkIsFoundFromTheGaiaSideAndTheRemoteSide()
    {
        $id = $this->links->link(
            $this->connectionId,
            self::WORKSPACE,
            'Issue',
            'issue-1',
            'jira.issue',
            '10001',
            'PROJ-12',
            'https://jira.example.com/browse/PROJ-12'
        );

        $local = $this->links->find($this->connectionId, 'Issue', 'issue-1', 'jira.issue');
        $remote = $this->links->findByRemote($this->connectionId, 'jira.issue', '10001');

        $this->assertSame($id, $local['id']);
        $this->assertSame($local, $remote);
        $this->assertSame(self::WORKSPACE, $local['workspaceId']);
        $this->assertSame('10001', $local['remoteId']);
        $this->assertSame('PROJ-12', $local['remoteKey']);
        $this->assertSame('https://jira.example.com/browse/PROJ-12', $local['remoteUrl']);
        $this->assertNull($local['remoteVersion']);
        $this->assertNull($local['lastSyncedHash']);
        $this->assertNull($local['lastSyncedAt']);
        $this->assertNotEmpty($local['dateCreated']);
    }

    public function testNoLinkIsNull()
    {
        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');

        $this->assertNull($this->links->find($this->connectionId, 'Issue', 'issue-1', 'trello.card'));
        $this->assertNull($this->links->find($this->connectionId, 'Milestone', 'issue-1', 'jira.issue'));
        $this->assertNull($this->links->find(create_guid(), 'Issue', 'issue-1', 'jira.issue'));
        $this->assertNull($this->links->findByRemote($this->connectionId, 'jira.issue', '10002'));
        $this->assertNull($this->links->findByRemote($this->connectionId, 'jira.epic', '10001'));
    }

    public function testLinkingTheSamePairAgainKeepsOneRowAndItsId()
    {
        $first = $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
        $second = $this->links->link(
            $this->connectionId,
            self::WORKSPACE,
            'Issue',
            'issue-1',
            'jira.issue',
            '10001',
            'PROJ-12'
        );

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->linkCount());
        $this->assertSame('PROJ-12', $this->links->find($this->connectionId, 'Issue', 'issue-1', 'jira.issue')['remoteKey']);
    }

    public function testRelinkingAGaiaRecordPointsItsLinkAtTheNewRemoteRecord()
    {
        $id = $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001', 'PROJ-12');

        $this->assertSame(
            $id,
            $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10002')
        );

        $this->assertSame(1, $this->linkCount());
        $this->assertNull($this->links->findByRemote($this->connectionId, 'jira.issue', '10001'));
        $link = $this->links->findByRemote($this->connectionId, 'jira.issue', '10002');
        $this->assertSame($id, $link['id']);
        $this->assertNull($link['remoteKey']);
    }

    public function testRelinkingKeepsTheSyncStateForTheSameRemoteRecordAndClearsItForAnother()
    {
        $id = $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
        $this->db->execute(
            'UPDATE integration_links SET "remoteVersion" = ?, "lastSyncedHash" = ?, "lastSyncedAt" = now() WHERE id = ?',
            ['7', 'hash-1', $id]
        );

        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001', 'PROJ-12');
        $same = $this->links->find($this->connectionId, 'Issue', 'issue-1', 'jira.issue');
        $this->assertSame('7', $same['remoteVersion']);
        $this->assertSame('hash-1', $same['lastSyncedHash']);
        $this->assertNotNull($same['lastSyncedAt']);

        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10002');
        $other = $this->links->find($this->connectionId, 'Issue', 'issue-1', 'jira.issue');
        $this->assertNull($other['remoteVersion']);
        $this->assertNull($other['lastSyncedHash']);
        $this->assertNull($other['lastSyncedAt']);
    }

    public function testAGaiaRecordHasOneLinkPerRemoteTypeAndConnection()
    {
        $other = create_guid();
        try {
            $jira = $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
            $epic = $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.epic', '10001');
            $elsewhere = $this->links->link($other, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
        } finally {
            $this->db->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$other]);
        }

        $this->assertCount(3, array_unique([$jira, $epic, $elsewhere]));
        $this->assertSame(2, $this->linkCount());
    }

    public function testARemoteRecordLinkedToAnotherGaiaRecordIsAConflict()
    {
        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');

        try {
            $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-2', 'jira.issue', '10001');
            $this->fail('a second Gaia record linked to the same remote record');
        } catch (LinkConflict $conflict) {
            $this->assertStringContainsString('jira.issue 10001', $conflict->getMessage());
        }

        $this->assertSame(1, $this->linkCount());
        $this->assertSame('issue-1', $this->links->findByRemote($this->connectionId, 'jira.issue', '10001')['localId']);
    }

    public function testAConflictInsideATransactionLeavesTheTransactionUsable()
    {
        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');

        $this->db->begin();
        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-3', 'jira.issue', '10003');
        try {
            $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-2', 'jira.issue', '10001');
            $this->fail('a second Gaia record linked to the same remote record');
        } catch (LinkConflict $conflict) {
            // The caller decides; its transaction goes on.
        }
        $this->links->link($this->connectionId, self::WORKSPACE, 'Issue', 'issue-2', 'jira.issue', '10002');
        $this->db->commit();

        $this->assertSame(3, $this->linkCount());
    }

    public function testAUniqueViolationFromAConcurrentInsertIsRetriedOnce()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isUnderTransaction')->willReturn(false);
        $db->expects($this->exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls(
            $this->throwException($this->uniqueViolation()),
            ['id' => 'link-1']
        );

        $id = (new LinkStore($db))->link('conn-1', self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');

        $this->assertSame('link-1', $id);
    }

    public function testAUniqueViolationOnTheRetryIsAConflict()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isUnderTransaction')->willReturn(false);
        $db->expects($this->exactly(2))->method('fetchOne')->willThrowException($this->uniqueViolation());

        $this->expectException(LinkConflict::class);

        (new LinkStore($db))->link('conn-1', self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
    }

    public function testOtherDatabaseErrorsAreNotRetried()
    {
        $error = new \PDOException('connection lost');
        $db = $this->createMock(AdapterInterface::class);
        $db->method('isUnderTransaction')->willReturn(false);
        $db->expects($this->once())->method('fetchOne')->willThrowException($error);

        $this->expectExceptionObject($error);

        (new LinkStore($db))->link('conn-1', self::WORKSPACE, 'Issue', 'issue-1', 'jira.issue', '10001');
    }

    /**
     * @return \PDOException What PDO throws for a row a unique index refuses
     */
    private function uniqueViolation(): \PDOException
    {
        // PDO reports the SQLSTATE as the code, a string.
        return new class ('SQLSTATE[23505]: Unique violation') extends \PDOException {
            protected $code = '23505';
        };
    }

    /**
     * @return int The connection's links
     */
    private function linkCount(): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM integration_links WHERE "connectionId" = ?',
            Enum::FETCH_ASSOC,
            [$this->connectionId]
        )['n'];
    }
}
