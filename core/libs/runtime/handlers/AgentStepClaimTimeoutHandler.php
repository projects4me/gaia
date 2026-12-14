<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Workflows\ActorStepTimeouts;
use Gaia\Libraries\Workflows\AgentStepTimers;

/**
 * Runs `workflow.actor.claim_timeout` timers: at a 'Run agent' step's claim deadline, times the step out when it
 * is still waiting (ActorStepTimeouts::claimDeadline).
 * A step that moved on in the meantime is left as it is and the job succeeds.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStepClaimTimeoutHandler extends AgentStepDeadlineTimer
{
    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return AgentStepTimers::CLAIM_KIND;
    }

    /**
     * {@inheritdoc}
     */
    protected function expire(ActorStepTimeouts $timeouts, string $stepId, \DateTimeImmutable $at, array $payload): void
    {
        $timeouts->claimDeadline($stepId, $at);
    }
}
