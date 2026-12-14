<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\AgentStepTimers;

/**
 * Runs `workflow.actor.finish_timeout` timers: at a 'Run agent' step's finish deadline, times the step out when it
 * is still waiting (ActorStepTimeouts::finishDeadline).
 * A step that moved on in the meantime is left as it is and the job succeeds.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepFinishTimeoutHandler extends AgentStepDeadlineTimer
{
    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return AgentStepTimers::FINISH_KIND;
    }

    /**
     * {@inheritdoc}
     */
    protected function expire(ActorStepTimeouts $timeouts, string $stepId, \DateTimeImmutable $at): void
    {
        $timeouts->finishDeadline($stepId, $at);
    }
}
