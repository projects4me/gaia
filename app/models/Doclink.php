<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Utils\TransactionScope;

/**
 * Doclink Model: a typed link (references, relates) from one doc to another,
 * in one project or across projects (Docs D-018).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Doclink extends Model
{
    /**
     * Save in a transaction, so the lock that docLinkBehavior takes before
     * the duplicate check holds until the link is stored. A save inside a
     * caller's transaction joins it.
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
