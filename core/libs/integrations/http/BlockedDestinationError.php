<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * A call to a destination the guard refuses: a scheme other than http(s), a host off the allowlist, or a host at a
 * blocked address (SSRF protection). Retrying cannot fix it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockedDestinationError extends NonRetryableJobError
{
}
