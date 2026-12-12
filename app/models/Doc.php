<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;
use Gaia\Libraries\Docs\DocLinks;

/**
 * Doc Model
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Doc extends Model
{
    /**
     * A deleted doc takes its links with it (Docs D-018), from either end.
     * softDeleteBehavior calls this once the doc is marked deleted.
     *
     * @return void
     */
    public function afterSoftDelete()
    {
        foreach ((new DocLinks())->of((string) $this->id) as $link) {
            $link->delete();
        }
    }
}
