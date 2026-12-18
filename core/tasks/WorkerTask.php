<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

use Gaia\Libraries\Capacity\CapacityCalibrationJob;
use Gaia\Libraries\Capacity\CapacityMeasurements;
use Gaia\Libraries\Capacity\InstallCalibration;
use Gaia\Libraries\Runtime\CorePressure;
use Gaia\Libraries\Runtime\DispatchSources;
use Gaia\Libraries\Runtime\InboxDispatcher;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\OutboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Telemetry\JobSpan;
use Gaia\Libraries\Telemetry\Tracing;
use Gaia\Libraries\Runtime\WorkerConnections;
use Gaia\Libraries\Clock\ScheduleSync;
use Gaia\Libraries\Runtime\WorkerRegistry;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\InboxRunStarter;
use Gaia\Libraries\Workflows\StuckRunRecovery;
use Gaia\Libraries\Workflows\WaitingAgentStepTimers;
use Gaia\Libraries\Workflows\WorkflowSchedules;
use Gaia\Libraries\Workflows\RunTokenBackfill;
use Gaia\Libraries\Workflows\RunStartNotices;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowRunLiveEvents;
use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCaps;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCapsSync;
use Gaia\Libraries\Workflows\WorkflowVersionBackfill;
use Phalcon\Cli\Task;

/**
 * Worker Task
 *
 * The durable runtime's worker process (PP-002; Runtime D-004):
 *
 * - `php cli.php worker run --lanes=internal,agent` runs the lanes' jobs until SIGTERM, woken by NOTIFY p4m_jobs and
 *   p4m_clock (which also reaps expired leases); on SIGTERM it lets the running job finish within the grace period and exits 0.
 * - `php cli.php worker drain --lanes=internal,agent` runs every job of the lanes that is due now, then exits; tests
 *   and api-tester cases use it to run async work deterministically.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Core\Tasks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerTask extends Task
{
    /**
     * Default action - shows help
     */
    public function mainAction()
    {
        echo 'Worker Task - Available actions:' . PHP_EOL;
        echo '  run --lanes=a,b   - Run the lanes\' jobs until SIGTERM, woken by NOTIFY' . PHP_EOL;
        echo '  drain --lanes=a,b - Run every job of the lanes that is due now, then exit' . PHP_EOL;
    }

    /**
     * Runs the lanes' jobs until told to stop.
     *
     * @param string ...$params --lanes=a,b
     */
    public function runAction(...$params)
    {
        $this->withWorker($params, function (Worker $worker, array $lanes) {
            $worker->run($lanes);
        }, true);
    }

    /**
     * Runs every job of the lanes that is due now, then exits.
     *
     * @param string ...$params --lanes=a,b
     */
    public function drainAction(...$params)
    {
        $this->withWorker($params, function (Worker $worker, array $lanes) {
            echo 'Jobs run: ' . $worker->drain($lanes) . PHP_EOL;
        });
    }

    /**
     * Build the worker on connections of its own, hand it to $use, then close them.
     *
     * @param array $params
     * @param callable $use fn(Worker $worker, string[] $lanes)
     * @param bool $register Whether the worker keeps a row in `workers`; `drain` does not
     * @return void
     */
    private function withWorker(array $params, callable $use, bool $register = false): void
    {
        $lanes = $this->lanes($params);
        $config = RuntimeConfig::fromSettings();
        $di = $this->getDI();
        $connections = new WorkerConnections(
            $config->workerConnections(),
            function () use ($di) {
                return $di->get('db');
            },
            function () use ($di) {
                // Gaia's models use the shared `db`, so the handler's writes join the job's transaction.
                return $di->getShared('db');
            }
        );
        $signals = new WorkerSignals($config->shutdownGraceSeconds());
        $logger = $GLOBALS['logger'] ?? null;
        if (!$logger instanceof \Phalcon\Logger\LoggerInterface) {
            throw new \RuntimeException('The worker needs the CLI logger: run it through cli.php.');
        }
        if (!$signals->install()) {
            $logger->warning('The pcntl extension is not loaded: SIGTERM stops the worker at once, without releasing its job.');
        }

        try {
            $work = new PostgresJobQueue($connections->work(), $config);
            $worker = new Worker(
                new PostgresJobQueue($connections->control(), $config),
                $work,
                $connections->work(),
                new JobNotifications($connections->control()),
                JobHandlers::discover(),
                $config,
                $signals,
                new LeaseReaper($connections->control(), $config),
                $logger,
                gethostname() . ':' . getmypid(),
                // The dispatcher's runs and first-step jobs commit with the row's dispatchedAt (outbox) or status
                // (integration inbox) on the work connection.
                new DispatchSources([
                    new OutboxDispatcher(
                        $connections->work(),
                        new EventRunStarter($connections->work(), $work, $logger),
                        $logger,
                        // Each committed row's runs are announced as workflow.run.started over Hermes, fail-open.
                        new RunStartNotices(new WorkflowRunLiveEvents(), $logger)
                    ),
                    new InboxDispatcher(
                        $connections->work(),
                        new InboxRunStarter($connections->work(), $work, $logger),
                        $logger
                    ),
                ]),
                // Stuck runs are taken on with the same models and queue the step jobs use.
                new StuckRunRecovery($connections->work(), $work),
                $register ? new WorkerRegistry($connections->control(), $config->heartbeatIntervalSeconds()) : null,
                // Only a long-running worker syncs; `drain` is for tests and leaves the schedules as they are.
                $register
                    ? ScheduleSync::onConnection(
                        $connections->control(),
                        $config,
                        [new WorkflowSchedules($config)],
                        [new WaitingAgentStepTimers($config)]
                    )
                    : null,
                // Data brought in line with new rules once per start, also only by a long-running worker.
                $register
                    ? [
                        new WorkflowVersionBackfill($connections->control()),
                        new RunTokenBackfill($connections->control()),
                        new RuntimeKeyCapsSync(
                            new RuntimeKeyCaps(new PostgresJobQueue($connections->control(), $config)),
                            new ConnectionKeyHolds(
                                $connections->control(),
                                new PostgresJobQueue($connections->control(), $config)
                            )
                        ),
                        // A new installation is calibrated once (Runtime D-016); the job runs on the queue.
                        new InstallCalibration(
                            $connections->control(),
                            new CapacityCalibrationJob(
                                $connections->control(),
                                new PostgresJobQueue($connections->control(), $config),
                                new CapacityMeasurements($connections->control()),
                                $config
                            )
                        ),
                    ]
                    : [],
                // One span per job attempt, in the job's trace (cli.php registers the tracer).
                new JobSpan(Tracing::current($di), $di),
                // Only a long-running worker judges the pressure (it samples the metrics store); `drain` is for tests.
                $register ? CorePressure::fromConfig($connections->control(), $config) : null
            );
            $use($worker, $lanes);
        } finally {
            $connections->close();
        }
    }

    /**
     * The lanes from `--lanes=a,b`.
     *
     * @param array $params
     * @return string[]
     * @throws \InvalidArgumentException When no lane is given
     */
    private function lanes(array $params): array
    {
        foreach ($params as $param) {
            if (strpos((string) $param, '--lanes=') === 0) {
                $lanes = array_values(array_filter(array_map('trim', explode(',', substr($param, 8))), 'strlen'));
                if ($lanes !== []) {
                    return $lanes;
                }
            }
        }

        throw new \InvalidArgumentException('Give the lanes to work on: --lanes=internal,agent');
    }
}
