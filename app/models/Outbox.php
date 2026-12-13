<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models;

use Gaia\Core\MVC\Models\Model;

/**
 * Outbox Model: one event a write raised, waiting for the durable runtime's
 * dispatcher (PP-001). Rows are appended only by
 * {@see \Gaia\Libraries\Runtime\OutboxWriter}.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Model
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Outbox extends Model
{
}
