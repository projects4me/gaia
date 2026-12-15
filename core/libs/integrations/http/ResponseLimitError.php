<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * A response over the call's limits: a body larger than the size cap, or more header lines or header bytes than the
 * header caps. The same call would get the same answer, so it is not retried.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ResponseLimitError extends NonRetryableJobError
{
}
