<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The `schedules` table (Clock D-001): reads a schedule row locked for the caller's transaction and writes its
 * definition, status and next due time, with bound parameters. A row is returned as stored (column name => value,
 * times in UTC as 'Y-m-d H:i:s').
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleStore
{
    public const STORAGE_FORMAT = 'Y-m-d H:i:s';

    private const NOW = "(now() AT TIME ZONE 'UTC')";

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection the caller's transaction runs on
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @return void
     * @throws \LogicException When no transaction is open
     */
    public function requireTransaction(): void
    {
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('A schedule can only be changed inside the transaction of the write it belongs to.');
        }
    }

    /**
     * The schedule of this name, locked until the transaction ends.
     *
     * @param  string $name
     * @return array|null
     */
    public function lockByName(string $name): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM schedules WHERE name = ? FOR UPDATE', Enum::FETCH_ASSOC, [$name]);

        return $row ?: null;
    }

    /**
     * The names of an owner type's schedules that are not disabled.
     *
     * @param  string $ownerType
     * @param  string $prefix    Only the names that start with it; all of them when empty
     * @return string[]
     */
    public function liveNamesOf(string $ownerType, string $prefix = ''): array
    {
        $sql = 'SELECT name FROM schedules WHERE "ownerType" = ? AND status <> ?';
        $bind = [$ownerType, 'disabled'];
        if ($prefix !== '') {
            $sql .= ' AND starts_with(name, ?)';
            $bind[] = $prefix;
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY name', Enum::FETCH_ASSOC, $bind);

        return array_column($rows, 'name');
    }

    /**
     * The schedule with this id, locked until the transaction ends.
     *
     * @param  string $id
     * @return array|null
     */
    public function lockById(string $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM schedules WHERE id = ? FOR UPDATE', Enum::FETCH_ASSOC, [$id]);

        return $row ?: null;
    }

    /**
     * Insert a schedule in the given status, with no next due time.
     *
     * @param  array  $definition The definition columns (see ScheduleDefinition::columns())
     * @param  string $status
     * @return array The inserted row
     */
    public function insert(array $definition, string $status): array
    {
        return $this->db->fetchOne(
            'INSERT INTO schedules (id, name, "ownerType", "ownerId", "workspaceId", expression, "intervalSeconds",'
            . ' timezone, "jobKind", lane, payload, "misfirePolicy", status, "nextDueAt", "dateCreated", "dateModified")'
            . ' VALUES (?, ?, ?, ?, ?, ?, CAST(? AS int), ?, ?, ?, ?, ?, ?, NULL, ' . self::NOW . ', ' . self::NOW . ')'
            . ' RETURNING *',
            Enum::FETCH_ASSOC,
            array_merge([create_guid()], self::definitionValues($definition), [$status])
        );
    }

    /**
     * Replace a schedule's definition; its status and next due time stay.
     *
     * @param  string $id
     * @param  array  $definition The definition columns, as for insert
     * @return void
     */
    public function updateDefinition(string $id, array $definition): void
    {
        $this->db->execute(
            'UPDATE schedules SET name = ?, "ownerType" = ?, "ownerId" = ?, "workspaceId" = ?, expression = ?,'
            . ' "intervalSeconds" = CAST(? AS int), timezone = ?, "jobKind" = ?, lane = ?, payload = ?,'
            . ' "misfirePolicy" = ?, "dateModified" = ' . self::NOW . ' WHERE id = ?',
            array_merge(self::definitionValues($definition), [$id])
        );
    }

    /**
     * @param  string                  $id
     * @param  string                  $status
     * @param  \DateTimeImmutable|null $nextDueAt
     * @return void
     */
    public function setStatus(string $id, string $status, ?\DateTimeImmutable $nextDueAt): void
    {
        $this->db->execute(
            'UPDATE schedules SET status = ?, "nextDueAt" = CAST(? AS timestamp), "dateModified" = ' . self::NOW
            . ' WHERE id = ?',
            [$status, self::stored($nextDueAt), $id]
        );
    }

    /**
     * @param  string                  $id
     * @param  \DateTimeImmutable|null $nextDueAt
     * @return void
     */
    public function setNextDueAt(string $id, ?\DateTimeImmutable $nextDueAt): void
    {
        $this->db->execute(
            'UPDATE schedules SET "nextDueAt" = CAST(? AS timestamp), "dateModified" = ' . self::NOW . ' WHERE id = ?',
            [self::stored($nextDueAt), $id]
        );
    }

    /**
     * A row's next due time.
     *
     * @param  array $row
     * @return \DateTimeImmutable|null
     */
    public static function nextDueAt(array $row): ?\DateTimeImmutable
    {
        $value = $row['nextDueAt'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    /**
     * @param  array $definition
     * @return array The definition's values in column order
     */
    private static function definitionValues(array $definition): array
    {
        return [
            $definition['name'],
            $definition['ownerType'],
            $definition['ownerId'],
            $definition['workspaceId'],
            $definition['expression'],
            $definition['intervalSeconds'],
            $definition['timezone'],
            $definition['jobKind'],
            $definition['lane'],
            $definition['payload'],
            $definition['misfirePolicy'],
        ];
    }

    /**
     * @param  \DateTimeImmutable|null $time
     * @return string|null
     */
    private static function stored(?\DateTimeImmutable $time): ?string
    {
        return $time === null ? null : gmdate(self::STORAGE_FORMAT, $time->getTimestamp());
    }
}
