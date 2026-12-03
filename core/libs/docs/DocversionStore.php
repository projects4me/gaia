<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * The data source of version retention and of doc history cleanup on doc
 * delete (Docs D-010). Its deletes are hard,
 * the deliberate exception to soft delete: the goal is to reclaim space. All
 * values are bound parameters.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionStore
{
    public const CHUNK = 500;

    /**
     * Docs that still have something to thin: two or more auto or checkpoint
     * versions in one retention bucket (hour from 24h to 7d, day from 7d to
     * 90d, ISO week after). Docs already thinned are not returned again.
     *
     * @param  \DateTimeImmutable $now
     * @param  int                $limit
     * @param  string             $afterId   continue after this doc id ('' from the start)
     * @return string[]
     */
    public function docIdsToThin(\DateTimeImmutable $now, int $limit, string $afterId = ''): array
    {
        $fmt = 'Y-m-d H:i:s';
        $d1 = $now->modify('-' . DocversionThinner::DAY . ' seconds')->format($fmt);
        $d7 = $now->modify('-' . (7 * DocversionThinner::DAY) . ' seconds')->format($fmt);
        $d90 = $now->modify('-' . (90 * DocversionThinner::DAY) . ' seconds')->format($fmt);
        $base = 'SELECT "docId" FROM docversion WHERE kind IN (\'auto\', \'checkpoint\') AND deleted = false AND "docId" > ? AND NOT EXISTS (SELECT 1 FROM docversion r WHERE r."restoredFromId" = docversion.id)';
        $sql = 'SELECT "docId" FROM ('
            . $base . ' AND "dateCreated" < ? AND "dateCreated" >= ? GROUP BY "docId", date_trunc(\'hour\', "dateCreated") HAVING COUNT(*) > 1'
            . ' UNION ' . $base . ' AND "dateCreated" < ? AND "dateCreated" >= ? GROUP BY "docId", date_trunc(\'day\', "dateCreated") HAVING COUNT(*) > 1'
            . ' UNION ' . $base . ' AND "dateCreated" < ? GROUP BY "docId", date_trunc(\'week\', "dateCreated") HAVING COUNT(*) > 1'
            . ') t GROUP BY "docId" ORDER BY "docId" LIMIT ' . max(1, $limit);

        $rows = $this->db()->fetchAll(
            $sql,
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$afterId, $d1, $d7, $afterId, $d7, $d90, $afterId, $d90]
        );

        return array_column($rows, 'docId');
    }

    /**
     * @param  string $docId
     * @return array each ['id', 'kind', 'dateCreated', 'restoredFromId']
     */
    public function versionsOf(string $docId): array
    {
        return $this->db()->fetchAll(
            'SELECT id, kind, "dateCreated", "restoredFromId" FROM docversion WHERE "docId" = ? AND deleted = false',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$docId]
        );
    }

    /**
     * Hard-deletes auto and checkpoint versions and their now unreferenced
     * states, in chunks, each in one transaction. A version that became named
     * or a restore since it was read is not deleted.
     *
     * @param  string[] $versionIds
     * @return int versions removed
     */
    public function deleteVersions(array $versionIds): int
    {
        $removed = 0;
        foreach (array_chunk(array_values($versionIds), self::CHUNK) as $ids) {
            $removed += $this->transactional(function ($db) use ($ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $rows = $db->fetchAll(
                    'DELETE FROM docversion WHERE id IN (' . $marks . ') AND kind IN (\'auto\', \'checkpoint\') AND NOT EXISTS (SELECT 1 FROM docversion r WHERE r."restoredFromId" = docversion.id) RETURNING "stateId"',
                    \Phalcon\Db\Enum::FETCH_ASSOC,
                    $ids
                );
                $stateIds = array_values(array_unique(array_filter(array_column($rows, 'stateId'))));
                if ($stateIds) {
                    $stateMarks = implode(',', array_fill(0, count($stateIds), '?'));
                    $db->execute(
                        'DELETE FROM docversionstate WHERE id IN (' . $stateMarks . ') AND NOT EXISTS (SELECT 1 FROM docversion v WHERE v."stateId" = docversionstate.id)',
                        $stateIds
                    );
                }

                return count($rows);
            });
        }

        return $removed;
    }

    /**
     * Hard-deletes every version and every state of a deleted doc, in one
     * transaction. Versions go first, then the states, so no state is left
     * pointing at a removed version.
     *
     * @param  string $docId
     * @return int versions removed
     */
    public function deleteAllForDoc(string $docId): int
    {
        return $this->transactional(function ($db) use ($docId) {
            $db->execute('DELETE FROM docversion WHERE "docId" = ?', [$docId]);
            $removed = $db->affectedRows();
            $db->execute('DELETE FROM docversionstate WHERE "docId" = ?', [$docId]);

            return $removed;
        });
    }

    /**
     * Hard-deletes up to $limit states no version points at, created before
     * the cutoff.
     *
     * @param  \DateTimeImmutable $createdBefore
     * @param  int                $limit
     * @return int states removed
     */
    public function deleteOrphanStates(\DateTimeImmutable $createdBefore, int $limit): int
    {
        $db = $this->db();
        $db->execute(
            'DELETE FROM docversionstate WHERE id IN (SELECT s.id FROM docversionstate s WHERE s."dateCreated" < ? AND NOT EXISTS (SELECT 1 FROM docversion v WHERE v."stateId" = s.id) LIMIT ' . max(1, $limit) . ')',
            [$createdBefore->format('Y-m-d H:i:s')]
        );

        return $db->affectedRows();
    }

    /**
     * @param  callable $work receives the connection
     * @return mixed
     */
    private function transactional(callable $work)
    {
        $db = $this->db();
        $db->begin();
        try {
            $result = $work($db);
            $db->commit();

            return $result;
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // No open transaction.
            }
            throw $e;
        }
    }

    /**
     * @return \Phalcon\Db\Adapter\AbstractAdapter
     */
    protected function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
