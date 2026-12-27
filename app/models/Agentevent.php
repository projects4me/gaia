<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Agent event Model (Agent runtime D-001): one thing that happened to an agent's work on an issue.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Agentevent extends Model
{
    /**
     * Whether a block's report or status change writes this event (AgentEvents), rather than a runtime posting it.
     *
     * @var bool
     */
    private $writtenForBlock = false;

    /**
     * Save the event in one transaction with what it changes: a hand-off resolves the blocks being retried
     * (agenteventBehavior, Agent runtime D-004), so a resolve that fails leaves no event.
     *
     * @return bool
     */
    public function save(): bool
    {
        return (bool) (new TransactionScope($this->getWriteConnection()))->join(function () {
            return parent::save();
        }, function ($saved) {
            return (bool) $saved;
        });
    }

    /**
     * @return void
     */
    public function markWrittenForBlock(): void
    {
        $this->writtenForBlock = true;
    }

    /**
     * @return bool
     */
    public function isWrittenForBlock(): bool
    {
        return $this->writtenForBlock;
    }
}
