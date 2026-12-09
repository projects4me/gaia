<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Chatroom Model: a direct thread between two people or a named group in a
 * project (see ThreadRoomRules).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Chatroom extends Model
{
    /**
     * A direct room stores an empty subject in the required column.
     * Set here rather than in initialize(), which runs before the parent sets
     * the table the metadata is read from.
     *
     * @return void
     */
    public function onConstruct()
    {
        parent::onConstruct();
        $this->allowEmptyStringValues(['subject']);
    }

    /**
     * The legacy status and type columns are NOT NULL in existing databases
     * (migrate never relaxes a column), so a new room the client sent without
     * them gets status 'open' and its roomType as type.
     *
     * @return void
     */
    public function beforeValidationOnCreate()
    {
        if (!isset($this->status) || (string) $this->status === '') {
            $this->status = 'open';
        }
        if (!isset($this->type) || (string) $this->type === '') {
            $this->type = $this->roomType;
        }
    }

    /**
     * Save in a transaction, so the direct-pair lock that chatRoomBehavior
     * takes before checking for an existing direct room holds until the room
     * is stored. A save inside a caller's transaction joins it.
     *
     * @return bool
     * @throws \Throwable
     */
    public function save(): bool
    {
        $connection = $this->getWriteConnection();
        if ($connection->isUnderTransaction()) {
            return parent::save();
        }

        return (new TransactionScope($connection))->run(
            function () {
                return parent::save();
            },
            function ($saved) {
                return $saved === true;
            }
        );
    }
}
