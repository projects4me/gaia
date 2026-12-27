<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\MVC\Models\Agentevent;
use Phalcon\Mvc\ModelInterface;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Writes the event a block's report or status change makes (Agent runtime D-001), on the block's connection, so it
 * joins the transaction the block is saved in: an event that cannot be written throws and rolls the block back.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentEvents
{
    /**
     * @param  ModelInterface $block The agent block (Agentblock).
     * @param  string      $kind    One of AgentBlockVocabulary::EVENT_KINDS.
     * @param  string      $agentId The agent the event is about (a repeat may come from another agent).
     * @param  string|null $note
     * @return void
     * @throws \RuntimeException When the event cannot be saved
     */
    public function record(ModelInterface $block, string $kind, string $agentId, ?string $note): void
    {
        $event = $this->newEvent();
        $event->markWrittenForBlock();
        $event->assign([
            'id' => create_guid(),
            'issueId' => (string) $block->issueId,
            'projectId' => (string) $block->projectId,
            'agentId' => $agentId,
            'blockId' => (string) $block->id,
            'kind' => $kind,
            'note' => $note,
            'serviceClientId' => $block->serviceClientId,
        ]);
        if (!$event->save()) {
            $messages = array_map('strval', (array) $event->getMessages());
            throw new \RuntimeException('The agent event could not be saved: ' . implode('; ', $messages));
        }
    }

    /**
     * @return Agentevent
     */
    protected function newEvent(): Agentevent
    {
        return new Agentevent();
    }
}
