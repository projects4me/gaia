<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Workflows\ActorSteps;
use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\AgentStepTimers;
use Gaia\Libraries\Workflows\UserTaskOverdue;
use Gaia\Libraries\Workflows\WorkflowRecords;

/**
 * Runs `workflow.actor.finish_timeout` timers: at a 'Run agent' step's finish deadline, times the step out when it
 * is still waiting (ActorStepTimeouts::finishDeadline); a user task whose payload carries an escalation is reassigned or
 * notified instead (UserTaskOverdue).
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
    protected function expire(ActorStepTimeouts $timeouts, string $stepId, \DateTimeImmutable $at, array $payload): void
    {
        if (isset($payload['escalation']) && is_array($payload['escalation'])) {
            (new UserTaskOverdue(new ActorSteps(), new WorkflowRecords()))->escalate($stepId, $payload['escalation']);

            return;
        }
        $timeouts->finishDeadline($stepId, $at);
    }
}
