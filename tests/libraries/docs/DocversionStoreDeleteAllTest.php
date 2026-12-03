<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocversionStore;
use PHPUnit\Framework\TestCase;

/**
 * Tests that deleting a doc's history removes its rows and only its rows (Docs D-010).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionStoreDeleteAllTest extends TestCase
{
    private const DOC = 'dvdel-doc-1';
    private const OTHER = 'dvdel-doc-2';

    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
    }

    public function testRemovesEveryVersionAndStateOfTheDocOnly(): void
    {
        $this->seed(self::DOC, 'a', 'auto');
        $this->seed(self::DOC, 'b', 'named');
        $this->seed(self::DOC, 'c', 'restore');
        $this->state(self::DOC, 'orphan');
        $this->seed(self::OTHER, 'x', 'auto');

        $removed = (new DocversionStore())->deleteAllForDoc(self::DOC);

        $this->assertSame(3, $removed);
        $this->assertSame(0, $this->rows('docversion', self::DOC));
        $this->assertSame(0, $this->rows('docversionstate', self::DOC));
        $this->assertSame(1, $this->rows('docversion', self::OTHER));
        $this->assertSame(1, $this->rows('docversionstate', self::OTHER));
    }

    public function testADocWithoutHistoryRemovesNothing(): void
    {
        $this->assertSame(0, (new DocversionStore())->deleteAllForDoc(self::DOC));
    }

    private function state(string $docId, string $id): void
    {
        $this->db()->execute(
            'INSERT INTO docversionstate (id, "docId", "projectId", "byteSize", "createdUser", "createdUserName", "dateCreated", deleted) VALUES (?, ?, ?, 1, ?, ?, now(), false)',
            ['dvdel-s-' . $id, $docId, 'dvdel-project', 'dvdel-user', 'dvdel']
        );
    }

    private function seed(string $docId, string $id, string $kind): void
    {
        $this->state($docId, $id);
        $this->db()->execute(
            'INSERT INTO docversion (id, "docId", "projectId", "stateId", kind, "byteSize", "schemaVersion", "createdUser", "createdUserName", "dateCreated", deleted) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?, now(), false)',
            ['dvdel-v-' . $id, $docId, 'dvdel-project', 'dvdel-s-' . $id, $kind, 'dvdel-user', 'dvdel']
        );
    }

    private function rows(string $table, string $docId): int
    {
        $row = $this->db()->fetchOne('SELECT COUNT(*) AS n FROM ' . $table . ' WHERE "docId" = ?', \Phalcon\Db\Enum::FETCH_ASSOC, [$docId]);

        return (int) $row['n'];
    }

    private function purge(): void
    {
        foreach (['docversion', 'docversionstate'] as $table) {
            $this->db()->execute('DELETE FROM ' . $table . ' WHERE "docId" IN (?, ?)', [self::DOC, self::OTHER]);
        }
    }

    private function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
