<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Clock\TimerSource;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Queues the deadline timers of the 'Run agent' steps still waiting (AgentStepTimers): the claim timer of a step not
 * claimed yet and the finish timer of a step not finished yet. Run at worker start (ScheduleSync), so steps that were
 * waiting before their timers existed get them; a timer whose job is live is not queued again (idempotency key).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WaitingAgentStepTimers implements TimerSource
{
    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @param RuntimeConfig $config
     */
    public function __construct(RuntimeConfig $config)
    {
        $this->config = $config;
    }

    /**
     * {@inheritdoc}
     */
    public function queueMissing(AdapterInterface $db): void
    {
        $timers = new AgentStepTimers(new PostgresJobQueue($db, $this->config));
        $steps = $db->fetchAll(
            'SELECT id, "runId", "kind", "status", "claimBy", "finishBy" FROM workflow_actor_steps'
            . ' WHERE deleted = false AND "status" IN (?, ?)'
            . ' AND (kind = ? OR (kind = ? AND "finishBy" IS NOT NULL))',
            Enum::FETCH_ASSOC,
            [ActorStepStatus::PENDING, ActorStepStatus::CLAIMED, RunAgentActor::KIND, AskUserActor::KIND]
        );
        foreach ($steps as $step) {
            if ($step['status'] === ActorStepStatus::PENDING && $step['kind'] === RunAgentActor::KIND) {
                $timers->queueClaim($step);
            }
            $timers->queueFinish($step);
        }
    }
}
