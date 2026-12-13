<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Clock\ClockState;

/**
 * Clock tick Model (Schedules D-002): the latest heartbeat of a subscriber.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Clocktick extends Model
{
    /**
     * Record the tick. A create never inserts a row per tick: once
     * clocktickBehavior has checked the tick, ClockState upserts the
     * subscriber's one row and notifies the workers in one transaction. The
     * record then carries the id of that row, which the response reads back.
     *
     * @return bool false when the tick is refused (the messages say why)
     */
    public function save(): bool
    {
        if ($this->fireEventCancel('beforeValidationOnCreate') === false) {
            return false;
        }

        $newId = (string) ($this->newId ?? $this->id);
        if ($newId === '') {
            throw new \LogicException('A clock tick needs an id for its first row.');
        }

        global $logger;
        $state = new ClockState($this->getDI()->get('db'), $logger ?? null);
        $id = $state->record(
            $newId,
            (string) $this->subscriber,
            (int) $this->sequence,
            (string) $this->at,
            (int) $this->intervalSeconds
        );
        $this->id = $id;
        $this->newId = $id;

        return true;
    }
}
