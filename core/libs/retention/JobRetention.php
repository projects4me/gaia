<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Deletes the finished jobs of one terminal status (succeeded, cancelled or dead) whose finishedAt is older than the
 * cutoff, with their attempts, in one statement (so one transaction per batch). Queued, leased and failed (to be
 * retried) jobs are never touched: the status is checked again on the row being deleted, so a job replayed while the
 * batch runs stays. The `terminal_finishedAt` index on jobs serves the query.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobRetention implements RetentionTarget
{
    /**
     * The statuses a job no longer leaves by itself.
     */
    public const TERMINAL = ['succeeded', 'cancelled', 'dead'];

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
    private $status;

    /**
     * @var int
     */
    private $periodDays;

    /**
     * @param  AdapterInterface $db
     * @param  string           $name
     * @param  string           $status One of TERMINAL.
     * @param  int              $periodDays
     * @throws \InvalidArgumentException When the status is not terminal.
     */
    public function __construct(AdapterInterface $db, string $name, string $status, int $periodDays)
    {
        if (!in_array($status, self::TERMINAL, true)) {
            throw new \InvalidArgumentException("Only finished jobs are cleaned up, not {$status} ones.");
        }
        $this->db = $db;
        $this->name = $name;
        $this->status = $status;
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
        $cutoff = $cutoff->format('Y-m-d H:i:s');
        $row = $this->db->fetchOne(
            'WITH gone AS ('
            . ' DELETE FROM jobs WHERE id IN ('
            . ' SELECT id FROM jobs WHERE status = ? AND "finishedAt" < CAST(? AS timestamp) LIMIT CAST(? AS int)'
            . ' ) AND status = ? AND "finishedAt" < CAST(? AS timestamp) RETURNING id'
            . '), attempts AS ('
            . ' DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM gone)'
            . ') SELECT COUNT(*) AS removed FROM gone',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$this->status, $cutoff, $limit, $this->status, $cutoff]
        );

        return (int) ($row['removed'] ?? 0);
    }
}
