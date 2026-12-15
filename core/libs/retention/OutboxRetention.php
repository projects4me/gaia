<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Deletes the outbox rows dispatched before the cutoff. Rows not yet dispatched are never touched: the dispatcher
 * still owes them. The `dispatched_dispatchedAt` index on outbox serves the query.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboxRetention implements RetentionTarget
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var int
     */
    private $periodDays;

    /**
     * @param AdapterInterface $db
     * @param int              $periodDays
     */
    public function __construct(AdapterInterface $db, int $periodDays)
    {
        $this->db = $db;
        $this->periodDays = $periodDays;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'outboxDispatched';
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
        $cutoff = $cutoff->format('Y-m-d H:i:s');
        $this->db->execute(
            'DELETE FROM outbox WHERE id IN ('
            . ' SELECT id FROM outbox WHERE "dispatchedAt" IS NOT NULL AND "dispatchedAt" < CAST(? AS timestamp)'
            . ' LIMIT CAST(? AS int)'
            . ') AND "dispatchedAt" IS NOT NULL',
            [$cutoff, $limit]
        );

        return (int) $this->db->affectedRows();
    }
}
