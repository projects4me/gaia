<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Exception\Conflict;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Schedule tick Model (Schedules D-001)
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Scheduletick extends Model
{
    /**
     * Postgres' SQLSTATE for a unique violation.
     */
    public const UNIQUE_VIOLATION = '23505';

    /**
     * Save the tick in a transaction (joining the caller's), so the
     * schedule.handler job that scheduletickJobBehavior queues after the insert
     * commits or rolls back with the tick (PP-001). The unique (name, slot)
     * index decides whether the slot is already recorded, with no read first,
     * so two replicas posting the same tick at once cannot both get through:
     * the second insert is refused as a 409 Conflict and queues nothing.
     *
     * @return bool
     * @throws Conflict When the tick of this name and slot is already recorded
     * @throws \Throwable When the job could not be queued; the tick is not saved
     */
    public function save(): bool
    {
        return (new TransactionScope($this->getWriteConnection()))->join(
            function () {
                try {
                    return parent::save();
                } catch (\PDOException $e) {
                    throw self::refusal($e, (string) $this->name, (string) $this->slot);
                }
            },
            function ($saved) {
                return $saved === true;
            }
        );
    }

    /**
     * What a failed insert is raised as: a unique violation means the tick is
     * already recorded (409 Conflict); any other database error is unchanged.
     *
     * @param  \PDOException $e
     * @param  string        $name
     * @param  string        $slot
     * @return \Exception
     */
    public static function refusal(\PDOException $e, string $name, string $slot): \Exception
    {
        if ((string) $e->getCode() !== self::UNIQUE_VIOLATION) {
            return $e;
        }

        return new Conflict("The tick of {$name} for {$slot} is already recorded.");
    }
}
