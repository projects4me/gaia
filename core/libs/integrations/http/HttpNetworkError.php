<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Runtime\RetryableJobError;

/**
 * A call that failed on the network (the host did not resolve, the connection was refused or reset, TLS failed): the
 * runtime retries it after a backoff (Runtime D-003).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class HttpNetworkError extends RetryableJobError
{
}
