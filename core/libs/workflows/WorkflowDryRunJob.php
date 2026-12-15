<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The `workflow.dryrun` job (Workflows D-014, PP-001): a dry run never runs in the request. `queue` adds the job of a
 * stored Workflowdryrun on the internal lane at high priority (the interactive lane is still reserved, PP-006), keyed by
 * the dry run's id so it is queued once; the caller does it inside the transaction that saves the row. `run` takes a
 * `queued` row, marks it running, walks the workflow with WorkflowDryRun against the payload stored at the request, and
 * stores the trace as `done`, or the message as `failed` when the dry run refuses to run (DryRunRefusal); any other error
 * propagates so the job retries. A row no
 * longer `queued` is left alone, so a job run again does nothing.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunJob
{
    /**
     * The job kind of a dry run.
     */
    public const KIND = 'workflow.dryrun';

    /**
     * The lane of a dry run's job.
     */
    public const LANE = 'internal';

    /**
     * Ahead of the default priority (100), so a person waiting on the trace is served before queued work.
     */
    public const PRIORITY = 10;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var JobQueue
     */
    private $jobs;

    /**
     * @var WorkflowDryRun|null Built on first use.
     */
    private $executor;

    /**
     * @param AdapterInterface    $db       The connection of the transaction the job runs in or is queued in.
     * @param JobQueue            $jobs     Queues on the same connection.
     * @param WorkflowDryRun|null $executor
     */
    public function __construct(AdapterInterface $db, JobQueue $jobs, ?WorkflowDryRun $executor = null)
    {
        $this->db = $db;
        $this->jobs = $jobs;
        $this->executor = $executor;
    }

    /**
     * @param  string $dryRunId
     * @return void
     */
    public function queue($dryRunId)
    {
        $this->jobs->enqueue(new NewJob(self::LANE, self::KIND, ['dryRunId' => (string) $dryRunId], [
            'priority' => self::PRIORITY,
            'idempotencyKey' => self::KIND . ':' . $dryRunId,
        ]));
    }

    /**
     * @param  array $payload dryRunId.
     * @return bool Whether a dry run was run.
     * @throws NonRetryableJobError When the payload names no dry run.
     */
    public function run(array $payload)
    {
        $id = isset($payload['dryRunId']) && is_string($payload['dryRunId']) ? $payload['dryRunId'] : '';
        if ($id === '') {
            throw new NonRetryableJobError('A workflow.dryrun job needs a dryRunId.');
        }
        $row = $this->db->fetchOne(
            'SELECT id, "workflowId", source, outcomes, payload, status FROM workflow_dry_runs'
            . ' WHERE id = ? AND deleted = false FOR UPDATE',
            Enum::FETCH_ASSOC,
            [$id]
        );
        if (!$row || $row['status'] !== DryRunStatus::QUEUED) {
            return false;
        }
        $this->mark($id, DryRunStatus::RUNNING);

        try {
            $result = $this->executor()->run(
                $row['workflowId'],
                $row['source'] === DryRunRequest::DRAFT ? null : $row['source'],
                self::decoded($row['payload']),
                self::triggerOf($row['payload']),
                self::decoded($row['outcomes'])
            );
        } catch (DryRunRefusal $failure) {
            // Only the expected refusals are stored: their message is written for the caller. Any other error
            // (a database error, a bug) propagates, so the job's transaction rolls back to `queued` and the runtime
            // retries it, and its internal message is never returned by GET.
            $this->mark($id, DryRunStatus::FAILED, null, $failure->getMessage());

            return true;
        }
        $this->mark($id, DryRunStatus::DONE, json_encode($result));

        return true;
    }

    /**
     * @param  string      $id
     * @param  string      $status
     * @param  string|null $result
     * @param  string|null $error
     * @return void
     */
    private function mark($id, $status, $result = null, $error = null)
    {
        $this->db->execute(
            'UPDATE workflow_dry_runs SET status = ?, result = COALESCE(?, result), error = ?, "dateModified" = ? WHERE id = ?',
            [$status, $result, $error, gmdate('Y-m-d H:i:s'), $id]
        );
    }

    /**
     * @param  string|null $json
     * @return array
     */
    private static function decoded($json)
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }

    /**
     * The trigger node the payload was built for.
     *
     * @param  string|null $json
     * @return string|null
     */
    private static function triggerOf($json)
    {
        $payload = self::decoded($json);

        return isset($payload['triggerNodeId']) ? (string) $payload['triggerNodeId'] : null;
    }

    /**
     * @return WorkflowDryRun
     */
    private function executor()
    {
        if ($this->executor === null) {
            $this->executor = new WorkflowDryRun();
        }

        return $this->executor;
    }
}
