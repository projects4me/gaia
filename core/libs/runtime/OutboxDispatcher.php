<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\RunStartNotices;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Logger\LoggerInterface;

/**
 * The dispatcher lane's work (Runtime D-005): takes the outbox rows not yet
 * dispatched, oldest first, and dispatches each in one transaction of its
 * own: the row is locked (`FOR UPDATE SKIP LOCKED`, so a second dispatcher
 * takes the next row), its runs and first-step jobs are written and its
 * `dispatchedAt` set, then all of it commits together. A row that fails is
 * rolled back, stays undispatched and is tried again on the next wake-up.
 * Once a row commits, the runs it started are announced (RunStartNotices,
 * workflow.run.started); a rolled-back row announces nothing.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboxDispatcher implements DispatchSource
{
    /**
     * Locks the oldest undispatched row no other dispatcher holds; served by the partial index outbox_undispatched.
     */
    private const NEXT_ROW = 'SELECT * FROM outbox WHERE "dispatchedAt" IS NULL%s'
        . ' ORDER BY "createdAt", id LIMIT 1 FOR UPDATE SKIP LOCKED';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var EventRunStarter
     */
    private $starter;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var RunStartNotices|null
     */
    private $notices;

    /**
     * @param AdapterInterface     $db      The connection the starter writes on (the worker's work connection).
     * @param EventRunStarter      $starter
     * @param LoggerInterface      $logger
     * @param RunStartNotices|null $notices Told about the runs a row started once it commits; nobody when null.
     */
    public function __construct(
        AdapterInterface $db,
        EventRunStarter $starter,
        LoggerInterface $logger,
        ?RunStartNotices $notices = null
    ) {
        $this->db = $db;
        $this->starter = $starter;
        $this->logger = $logger;
        $this->notices = $notices;
    }

    /**
     * Dispatches up to a batch of rows, each in its own transaction.
     *
     * @param  int $batch
     * A row that fails does not use up the batch: it is passed over for the rest of the call, so failing rows
     * never keep the rows behind them waiting.
     *
     * @return int The number of rows dispatched; rows that failed are not counted and are left for the next call.
     */
    public function dispatchBatch(int $batch): int
    {
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('The outbox dispatcher runs its own transactions; call it outside one.');
        }
        $dispatched = 0;
        $failed = [];
        while ($dispatched < $batch) {
            $row = null;
            $this->db->begin();
            try {
                $row = $this->nextRow($failed);
                if ($row === null) {
                    $this->db->rollback();
                    break;
                }
                $runIds = $this->starter->start($row);
                $started = $this->starter->startedRuns();
                $this->db->execute(
                    'UPDATE outbox SET "dispatchedAt" = ? WHERE id = ?',
                    [(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'), $row['id']]
                );
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->rollback();
                if ($row === null) {
                    // The claim itself failed: the connection is not usable for the next row either.
                    throw $error;
                }
                $failed[] = (string) $row['id'];
                $this->logger->error('outbox row not dispatched', [
                    'event_id' => $row['eventId'],
                    'event' => $row['eventName'],
                    'error' => $error->getMessage(),
                ]);
                continue;
            }
            $dispatched++;
            if ($this->notices !== null) {
                $this->notices->told($started);
            }
            $this->logger->info('outbox row dispatched', [
                'event_id' => $row['eventId'],
                'event' => $row['eventName'],
                'runs' => count($runIds),
            ]);
        }

        return $dispatched;
    }

    /**
     * Locks the next row to dispatch, passing over the rows that failed in this batch.
     *
     * @param  string[] $failed
     * @return array|null
     */
    private function nextRow(array $failed): ?array
    {
        $skip = $failed === [] ? '' : ' AND id NOT IN (' . implode(', ', array_fill(0, count($failed), '?')) . ')';
        $row = $this->db->fetchOne(sprintf(self::NEXT_ROW, $skip), Enum::FETCH_ASSOC, $failed);

        return $row ?: null;
    }

    /**
     * @return void
     */
    private function rollback(): void
    {
        try {
            if ($this->db->isUnderTransaction()) {
                $this->db->rollback();
            }
        } catch (\Throwable $error) {
            $this->logger->warning('outbox rollback failed', ['error' => $error->getMessage()]);
        }
    }
}
