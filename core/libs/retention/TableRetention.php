<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Deletes the rows of one table whose time column is older than the cutoff and that match a condition, in one
 * statement per batch. The table, column and condition are fixed by the code that registers the target (see
 * RetentionTargets), never by input. The condition is checked again on the row being deleted.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TableRetention implements RetentionTarget
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $name;

    /**
     * @var string
     */
    private $table;

    /**
     * @var string
     */
    private $column;

    /**
     * @var string
     */
    private $condition;

    /**
     * @var int
     */
    private $periodDays;

    /**
     * @param AdapterInterface $db
     * @param string           $name      The target's name (its key in config/retention.php).
     * @param string           $table
     * @param string           $column    The time column, without quotes.
     * @param string           $condition A SQL condition on the table's columns that rows must meet to be deleted.
     * @param int              $periodDays
     */
    public function __construct(
        AdapterInterface $db,
        string $name,
        string $table,
        string $column,
        string $condition,
        int $periodDays
    ) {
        $this->db = $db;
        $this->name = $name;
        $this->table = $table;
        $this->column = $column;
        $this->condition = $condition;
        $this->periodDays = $periodDays;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * {@inheritdoc}
     */
    public function periodDays(): int
    {
        return $this->periodDays;
    }

    /**
     * {@inheritdoc}
     */
    public function deleteBatch(\DateTimeImmutable $cutoff, int $limit): int
    {
        $where = '(' . $this->condition . ') AND "' . $this->column . '" < CAST(? AS timestamp)';
        $this->db->execute(
            'DELETE FROM ' . $this->table . ' WHERE id IN (SELECT id FROM ' . $this->table . ' WHERE ' . $where
            . ' LIMIT CAST(? AS int)) AND ' . $where,
            [$cutoff->format('Y-m-d H:i:s'), $limit, $cutoff->format('Y-m-d H:i:s')]
        );

        return (int) $this->db->affectedRows();
    }
}
