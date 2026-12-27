<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\MVC\Models\Agentblock;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Column;
use Phalcon\Db\Enum;

/**
 * Finds the open block a reported block repeats (Agent runtime D-001): the live block on the same issue with the
 * same signature hash whose status is not resolved. The search holds a transaction-scoped advisory lock on the issue
 * and hash first, so two reports of the same block at once make one row: the second waits for the first to commit
 * and then finds its row. The open block is read FOR UPDATE, so a change resolving it at the same time either waits
 * for the repeat or, when it commits first, leaves the repeat to make a new block.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockRepeats
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db The connection the block is saved on.
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param  string $issueId
     * @param  string $signatureHash
     * @return Agentblock|null
     * @throws \LogicException When called outside a transaction (the lock would not hold)
     */
    public function lockAndFindOpen(string $issueId, string $signatureHash): ?Agentblock
    {
        if (!$this->db->isUnderTransaction()) {
            throw new \LogicException('A repeated block can only be looked for inside a transaction.');
        }
        $this->db->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            Enum::FETCH_ASSOC,
            ['agentblock:' . $issueId . ':' . $signatureHash],
            [Column::BIND_PARAM_STR]
        );

        return $this->findOpen($issueId, $signatureHash);
    }

    /**
     * @param  string $issueId
     * @param  string $signatureHash
     * @return Agentblock|null
     */
    protected function findOpen(string $issueId, string $signatureHash): ?Agentblock
    {
        $row = $this->db->fetchOne(
            'SELECT "id" FROM agent_blocks WHERE "issueId" = ? AND "signatureHash" = ? AND "status" <> ? AND "deleted" = false'
            . ' ORDER BY "firstBlockedAt" DESC LIMIT 1 FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$issueId, $signatureHash, V::STATUS_RESOLVED],
            [Column::BIND_PARAM_STR, Column::BIND_PARAM_STR, Column::BIND_PARAM_STR]
        );
        if (!$row) {
            return null;
        }

        return Agentblock::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => (string) $row['id']],
        ]) ?: null;
    }
}
