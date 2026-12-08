<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Conversation room Model: a project thread (discussion or vote), a direct
 * thread between two people or a named group (see ThreadRoomRules).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Conversationroom extends Model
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
     * Save in a transaction, so the direct-pair lock that
     * conversationRoomBehavior takes before checking for an existing direct
     * room holds until the room is stored. A save inside a caller's
     * transaction joins it.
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

    public function afterCreate()
    {
        if (!empty($this->issueId)){
            $issue = Issue::findFirst("id = '".$this->issueId."'");
            $issue->conversationRoomId = $this->newId;
            $issue->save();
        }
    }
}