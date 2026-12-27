<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Agents\Blocks\AgentBlockRepeats;
use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary;
use Gaia\Libraries\Agents\Blocks\AgentEvents;
use Gaia\Libraries\Agents\Blocks\SignatureBlockerDetector;
use Gaia\Libraries\Utils\Savepoint;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Agent block Model (Agent runtime D-001): one block of an agent's work on an issue.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Agentblock extends Model
{
    /**
     * Save the block in one transaction with the event it writes. A new block that repeats an open one (same issue
     * and signature hash, AgentBlockRepeats) is not inserted: once agentblockBehavior has checked the report, the
     * open block's lastBlockedAt (and its reason, detail and blocker when reported) is updated and a blocked event
     * added. A repeat of a block being retried (retry_due or retrying) is that retry failing: the block moves back to
     * open, which writes the blocked event and plans the next retry (agentblockBehavior, Agent runtime D-004). The
     * record then carries the open block's id, which the response reads back. Either way the block's signature is
     * then given its blocker issue when it needs one (SignatureBlockerDetector, Agent runtime D-005), in the same
     * transaction.
     *
     * @return bool false when the report is refused (the messages say why)
     */
    public function save(): bool
    {
        if ($this->getDirtyState() !== self::DIRTY_STATE_TRANSIENT) {
            return $this->saveInScope(function () {
                return parent::save();
            });
        }

        return $this->saveInScope(function () {
            return $this->report();
        });
    }

    /**
     * @param  callable $work
     * @return bool
     */
    private function saveInScope(callable $work): bool
    {
        return (bool) (new TransactionScope($this->getWriteConnection()))->join($work, function ($saved) {
            return (bool) $saved;
        });
    }

    /**
     * @return bool
     */
    private function report(): bool
    {
        if ($this->fireEventCancel('beforeValidationOnCreate') === false) {
            return false;
        }
        $open = (new AgentBlockRepeats($this->getWriteConnection()))
            ->lockAndFindOpen((string) $this->issueId, (string) $this->signatureHash);
        if ($open !== null) {
            return $this->repeat($open) && $this->detectBlocker($open);
        }

        return parent::save() && $this->detectBlocker($this);
    }

    /**
     * @param  Agentblock $block The block reported, or the open block a repeat updated.
     * @return bool
     */
    private function detectBlocker(Agentblock $block): bool
    {
        // Grouping is a side effect of the report: a failure there (a refused blocker issue, link or save) is rolled
        // back to the savepoint and logged, so the block itself is still recorded and retried or escalated by class.
        $error = (new Savepoint($this->getWriteConnection(), 'agent_blocker_detect'))->run(function () use ($block) {
            SignatureBlockerDetector::fromLimits()
                ->detect($block, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            return null;
        });
        if ($error !== null) {
            error_log('agent.blocker: grouping block ' . $block->id . ' failed: ' . $error);
        }

        return true;
    }

    /**
     * @param  Agentblock $open
     * @return bool
     */
    private function repeat(Agentblock $open): bool
    {
        $open->lastBlockedAt = $this->lastBlockedAt;
        $retryFailed = in_array((string) $open->status, AgentBlockVocabulary::RETRY_STATUSES, true);
        if ($retryFailed) {
            $open->status = AgentBlockVocabulary::STATUS_OPEN;
        }
        foreach (['reason', 'detail', 'blockerIssueId'] as $field) {
            if ($this->$field !== null) {
                $open->$field = $this->$field;
            }
        }
        if (!$open->save()) {
            foreach ($open->getMessages() as $message) {
                $this->appendMessage($message);
            }
            return false;
        }
        if (!$retryFailed) {
            (new AgentEvents())->record($open, AgentBlockVocabulary::EVENT_BLOCKED, (string) $this->agentId, $this->reason);
        }
        $this->id = $open->id;
        $this->newId = $open->id;

        return true;
    }
}
