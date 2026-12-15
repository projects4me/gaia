<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Workflows\StepTimeoutError;

/**
 * A call that ran out of time, connecting or in total. It is retried like any retryable failure; once the attempts
 * are used the step fails with the error class `timeout`, so the node can route `error:timeout` (Workflows D-008).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class HttpTimeoutError extends StepTimeoutError
{
}
