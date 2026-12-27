<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;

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
