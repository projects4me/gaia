<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The budgets of one workflow (Limits D-003): it may start at most workflow.runsPerHour runs in the last hour, and its
 * steps may take at most workflow.processingMinutesPer12h of processing time (the sum of their durations) finished in
 * the last 12 hours. Both limits resolve with the workflow's own and its workspace's overrides. Each is one indexed
 * query; like ChainBudget the count is taken before the run is written, so parallel dispatchers may overshoot by their
 * number. Runs already in flight are not touched.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowBudget
{
    /**
     * Refused: the workflow already started its runs per hour.
     */
    public const RUNS = 'budget_runs';

    /**
     * Refused: the workflow's steps already used their processing time of the last 12 hours.
     */
    public const TIME = 'budget_time';

    private const RUNS_WINDOW_SECONDS = 3600;

    private const TIME_WINDOW_SECONDS = 43200;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var RecordLimitScopes
     */
    private $scopes;

    /**
     * @var LimitResolver
     */
    private $limits;

    /**
     * @var ProtectionLog
     */
    private $protectionLog;

    /**
     * @param AdapterInterface        $db     The connection of the caller's transaction.
     * @param RecordLimitScopes|null  $scopes Loads a workflow's limit scope.
     * @param LimitResolver|null      $limits
     * @param ProtectionLog|null      $protectionLog Writes the workflow.budget_refused line of each refusal
     */
    public function __construct(
        AdapterInterface $db,
        ?RecordLimitScopes $scopes = null,
        ?LimitResolver $limits = null,
        ?ProtectionLog $protectionLog = null
    ) {
        $this->protectionLog = $protectionLog ?: new ProtectionLog();
        $this->db = $db;
        $this->scopes = $scopes ?: new RecordLimitScopes();
        $this->limits = $limits ?: LimitResolver::fromConfig();
    }

    /**
     * Why the workflow may not start a run now.
     *
     * @param  string          $workflowId
     * @param  LimitScope|null $scope      The workflow's limit scope; loaded from its records when null.
     * @return string|null RUNS, TIME, or null when the workflow may start a run.
     */
    public function refusal($workflowId, ?LimitScope $scope = null)
    {
        $workflowId = (string) $workflowId;
        $scope = $scope ?: ($this->scopes->scopes(LimitDefinition::LAYER_WORKFLOW, [$workflowId])[$workflowId] ?? LimitScope::system());

        if ($this->runsInLastHour($workflowId) >= (int) $this->limits->effective('workflow.runsPerHour', $scope)) {
            $this->protectionLog->budgetRefused($workflowId, self::RUNS);

            return self::RUNS;
        }
        $allowedMs = (int) $this->limits->effective('workflow.processingMinutesPer12h', $scope) * 60000;
        if ($this->processingMsInWindow($workflowId) >= $allowedMs) {
            $this->protectionLog->budgetRefused($workflowId, self::TIME);

            return self::TIME;
        }

        return null;
    }

    /**
     * @param  string $workflowId
     * @return int Runs created in the last hour, deleted ones included.
     */
    private function runsInLastHour($workflowId)
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS runs FROM workflow_runs WHERE "workflowId" = ? AND "dateCreated" > ?',
            Enum::FETCH_ASSOC,
            [$workflowId, gmdate('Y-m-d H:i:s', time() - self::RUNS_WINDOW_SECONDS)]
        );

        return (int) ($row['runs'] ?? 0);
    }

    /**
     * @param  string $workflowId
     * @return int Milliseconds the workflow's steps that finished in the last 12 hours took.
     */
    private function processingMsInWindow($workflowId)
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(s."durationMs"), 0) AS ms FROM workflow_runs r '
            . 'JOIN workflow_run_steps s ON s."runId" = r.id '
            . 'WHERE r."workflowId" = ? AND s."finishedAt" > ?',
            Enum::FETCH_ASSOC,
            [$workflowId, gmdate('Y-m-d H:i:s', time() - self::TIME_WINDOW_SECONDS)]
        );

        return (int) ($row['ms'] ?? 0);
    }
}
