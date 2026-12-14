<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The states of a workflow run and of each of its steps. A run stands where
 * its tokens put it (RunTokens::runStatus): running while one is active,
 * waiting while every live token waits for an actor or a timer (see
 * ActorStepStatus), completed when no token remains. An operator
 * cancels a running or waiting run (RunCancellation); its waiting steps are
 * cancelled with it. A run whose step fails with no error port to catch it is
 * compensating while the compensation paths of its completed steps run
 * (RunCompensation), and failed once they are done.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunStatus
{
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const WAITING = 'waiting';
    public const CANCELLED = 'cancelled';
    public const COMPENSATING = 'compensating';
}
