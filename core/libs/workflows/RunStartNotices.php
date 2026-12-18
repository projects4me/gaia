<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Logger\LoggerInterface;

/**
 * Tells the outside about the runs the worker started, once the transaction
 * that started them has committed (OutboxDispatcher). It fails open: a failure
 * to tell about a run (a throw or an undelivered notice) is logged and never
 * touches the run. The rest of that batch is skipped, so an unreachable
 * receiver costs one timeout per batch, not one per run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunStartNotices
{
    /**
     * @var WorkflowRunStarts
     */
    private $starts;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @param WorkflowRunStarts    $starts Told about each started run.
     * @param LoggerInterface|null $logger Where a failure to tell is logged; nowhere when null.
     */
    public function __construct(WorkflowRunStarts $starts, ?LoggerInterface $logger = null)
    {
        $this->starts = $starts;
        $this->logger = $logger;
    }

    /**
     * @param  array[] $runs As EventRunStarter::startedRuns gives them.
     * @return void
     */
    public function told(array $runs)
    {
        $runs = array_values($runs);
        foreach ($runs as $index => $run) {
            try {
                $error = $this->starts->started($run) === false ? 'not delivered' : null;
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
            }
            if ($error === null) {
                continue;
            }
            if ($this->logger !== null) {
                $this->logger->error('workflow run start not announced', [
                    'run_id' => $run['runId'] ?? null,
                    'skipped' => count($runs) - 1 - $index,
                    'error' => $error,
                ]);
            }
            return;
        }
    }
}
