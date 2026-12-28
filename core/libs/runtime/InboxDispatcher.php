<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Integrations\Webhooks\WebhookInbox;
use Gaia\Libraries\Workflows\InboxRunStarter;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;
use Phalcon\Logger\LoggerInterface;

/**
 * The dispatcher lane's work on the integration inbox (Workflows D-016): takes the stored webhook deliveries not yet
 * dispatched (`received`), oldest first, and dispatches each in one transaction of its own: the row is locked
 * (`FOR UPDATE SKIP LOCKED`, so a second dispatcher takes the next row), the runs of the integration flows listening
 * to it and their first-step jobs are written and its status set to `processed`, or `ignored` when no flow listens,
 * then all of it commits together. A row that fails is rolled back, stays `received` and is tried again on the next
 * wake-up.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class InboxDispatcher implements DispatchSource
{
    /**
     * Locks the oldest received row no other dispatcher holds.
     */
    private const NEXT_ROW = 'SELECT id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
        . ' "remoteType", "remoteId"'
        . ' FROM integration_inbox WHERE status = ? AND deleted = false%s'
        . ' ORDER BY "receivedAt", id LIMIT 1 FOR UPDATE SKIP LOCKED';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var InboxRunStarter
     */
    private $starter;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param AdapterInterface $db      The connection the starter writes on (the worker's work connection).
     * @param InboxRunStarter  $starter
     * @param LoggerInterface  $logger
     */
    public function __construct(AdapterInterface $db, InboxRunStarter $starter, LoggerInterface $logger)
    {
        $this->db = $db;
        $this->starter = $starter;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     *
     * A row that fails does not use up the batch: it is passed over for the rest of the call, so failing rows never
     * keep the rows behind them waiting.
     */
    public function dispatchBatch(int $batch): int
    {
        if ($this->db->isUnderTransaction()) {
            throw new \LogicException('The inbox dispatcher runs its own transactions; call it outside one.');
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
                $flows = $this->starter->start($row);
                $status = $flows === [] ? WebhookInbox::IGNORED : WebhookInbox::PROCESSED;
                $this->db->execute(
                    'UPDATE integration_inbox SET status = ?, "dateModified" = ? WHERE id = ?',
                    [$status, gmdate('Y-m-d H:i:s'), $row['id']]
                );
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->rollback();
                if ($row === null) {
                    // The claim itself failed: the connection is not usable for the next row either.
                    throw $error;
                }
                $failed[] = (string) $row['id'];
                $this->logger->error('inbox row not dispatched', [
                    'inbox_id' => $row['id'],
                    'event_type' => $row['eventType'],
                    'error' => $error->getMessage(),
                ]);
                continue;
            }
            $dispatched++;
            $this->logger->info('inbox row dispatched', [
                'inbox_id' => $row['id'],
                'event_type' => $row['eventType'],
                'status' => $status,
                'runs' => count(array_filter(array_column($flows, 'runId'))),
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
        $row = $this->db->fetchOne(
            sprintf(self::NEXT_ROW, $skip),
            Enum::FETCH_ASSOC,
            array_merge([WebhookInbox::RECEIVED], $failed)
        );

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
            $this->logger->warning('inbox rollback failed', ['error' => $error->getMessage()]);
        }
    }
}
