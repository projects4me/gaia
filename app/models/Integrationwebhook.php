<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;

/**
 * Integrationwebhook Model. An update writes only the fields it changed (dynamic update): a delete marks the row
 * `removing` while a register job may be storing its remote id (Integrations D-017), and writing every column back
 * from the request's read would drop that id and leave the remote webhook behind.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Integrationwebhook extends Model
{
    /**
     * {@inheritdoc}
     */
    public function initialize()
    {
        parent::initialize();
        $this->useDynamicUpdate(true);
    }
}
