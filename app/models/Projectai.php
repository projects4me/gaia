<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Exception\Conflict;

/**
 * Projectai Model: the AI switch and limits of one project (Docs AI)
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Projectai extends Model
{
    /**
     * Postgres' SQLSTATE for a unique violation.
     */
    public const UNIQUE_VIOLATION = '23505';

    /**
     * Save the row. The behaviour refuses a second row for a project after a read; the unique index on projectId
     * decides two concurrent creates, and the loser is refused as a 409 Conflict.
     *
     * @return bool
     * @throws Conflict When the project already has its row
     */
    public function save(): bool
    {
        try {
            return parent::save();
        } catch (\PDOException $e) {
            throw self::refusal($e, (string) $this->projectId);
        }
    }

    /**
     * What a failed insert is raised as: a unique violation means the project already has its row (409 Conflict);
     * any other database error is unchanged.
     *
     * @param  \PDOException $e
     * @param  string        $projectId
     * @return \Exception
     */
    public static function refusal(\PDOException $e, string $projectId): \Exception
    {
        if ((string) $e->getCode() !== self::UNIQUE_VIOLATION) {
            return $e;
        }

        return new Conflict("The project {$projectId} already has its AI settings.");
    }
}
