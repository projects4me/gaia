<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

/**
 * A retention batch failed and its savepoint could not be rolled back, so the transaction is no longer usable: the
 * runner does not go on to the next target but fails the run (the worker rolls the job back). The batch's own error
 * is the previous exception.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionScopeBroken extends \RuntimeException
{
}
