<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Deletes the worker rows whose last report is older than the cutoff (Runtime D-010): a graceful stop writes
 * lastSeenAt with stoppedAt, so lastSeenAt is the last heartbeat or the stop, whichever came last. A running worker
 * reports far more often than the period, so only stopped or long-silent workers go.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerRetention implements RetentionTarget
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
        return 'workersStopped';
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
            'DELETE FROM workers WHERE id IN ('
            . ' SELECT id FROM workers WHERE "lastSeenAt" < CAST(? AS timestamp) LIMIT CAST(? AS int)'
            . ') AND "lastSeenAt" < CAST(? AS timestamp)',
            [$cutoff, $limit, $cutoff]
        );

        return (int) $this->db->affectedRows();
    }
}
