<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * Reads how much of a project's Docs AI allowance its Docassist rows have used (Docs D-008), and holds the project's
 * advisory lock so a count and the insert that follows it are not interleaved with another request's.
 *
 * Times are UTC, as dateCreated is stored (dateCreatedBehavior).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistUsage
{
    /**
     * The prefix hashed with the project id into the advisory lock key (pg_advisory_xact_lock).
     */
    const LOCK_PREFIX = 'gaia.docassist.';

    const FORMAT = 'Y-m-d H:i:s';

    /**
     * Take the project's Docassist lock until the current transaction ends. Outside a transaction the lock would end
     * with the statement.
     *
     * @param  string $projectId
     * @return void
     * @throws \LogicException When no transaction is open
     */
    public function lock(string $projectId)
    {
        $db = $this->db();
        if (!$db->isUnderTransaction()) {
            throw new \LogicException('Docassist usage can only be locked inside a transaction.');
        }
        $db->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::LOCK_PREFIX . $projectId],
            [\Phalcon\Db\Column::BIND_PARAM_STR]
        );
    }

    /**
     * Requests in the project (of one user when given) created at or after $since. Rejected rows are not counted,
     * so retries while blocked do not extend the block, nor are proactive runs: no person asked for them.
     *
     * @param  string             $projectId
     * @param  string|null        $userId
     * @param  \DateTimeImmutable $since
     * @return int
     */
    public function requestsSince(string $projectId, ?string $userId, \DateTimeImmutable $since): int
    {
        list($where, $bind) = $this->scope($projectId, $userId, $since);
        $row = $this->db()->fetchOne(
            'SELECT COUNT(*) AS n FROM docassists WHERE ' . $where . ' AND status <> \'rejected\' AND kind <> \'proactive\'',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            $bind
        );
        return (int) ($row['n'] ?? 0);
    }

    /**
     * The cost in USD of the project's requests (of one user when given) created at or after $since.
     *
     * @param  string             $projectId
     * @param  string|null        $userId
     * @param  \DateTimeImmutable $since
     * @return float
     */
    public function costSince(string $projectId, ?string $userId, \DateTimeImmutable $since): float
    {
        list($where, $bind) = $this->scope($projectId, $userId, $since);
        $row = $this->db()->fetchOne(
            'SELECT COALESCE(SUM("costUsd"), 0) AS total FROM docassists WHERE ' . $where,
            \Phalcon\Db\Enum::FETCH_ASSOC,
            $bind
        );
        return (float) ($row['total'] ?? 0);
    }

    /**
     * The cost in USD of the doc's proactive runs created at or after $since.
     *
     * @param  string             $docId
     * @param  \DateTimeImmutable $since
     * @return float
     */
    public function proactiveDocCostSince(string $docId, \DateTimeImmutable $since): float
    {
        $row = $this->db()->fetchOne(
            'SELECT COALESCE(SUM("costUsd"), 0) AS total FROM docassists'
            . ' WHERE "docId" = ? AND kind = \'proactive\' AND deleted = false AND "dateCreated" >= ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$docId, $since->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT)]
        );
        return (float) ($row['total'] ?? 0);
    }

    /**
     * @param  string             $projectId
     * @param  string|null        $userId
     * @param  \DateTimeImmutable $since
     * @return array [where clause with placeholders, bind values]
     */
    private function scope(string $projectId, ?string $userId, \DateTimeImmutable $since)
    {
        $where = '"projectId" = ? AND deleted = false AND "dateCreated" >= ?';
        $bind = [$projectId, $since->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT)];
        if ($userId !== null) {
            $where .= ' AND "requestedBy" = ?';
            $bind[] = $userId;
        }
        return [$where, $bind];
    }

    /**
     * @return \Phalcon\Db\Adapter\AdapterInterface
     */
    protected function db()
    {
        return \Phalcon\Di\Di::getDefault()->getShared('db');
    }
}
