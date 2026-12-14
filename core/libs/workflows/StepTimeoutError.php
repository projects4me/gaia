<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\RetryableJobError;

/**
 * A step that gave up waiting on something (a third party that did not answer in time). The runtime retries it like
 * any retryable failure; once the job's attempts are used the step fails with the error class `timeout`, which the
 * node's `error:timeout` port catches (ErrorPorts, Workflows D-008).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepTimeoutError extends RetryableJobError
{
}
