<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Logger\LoggerInterface;

/**
 * Runs the retention targets (PP-007, Runtime D-008): each target deletes its rows older than its period batch by
 * batch, until a batch comes back short or its share of the time budget is spent. Before each batch the runner
 * checks the whole budget and asks the caller (lease lost, job cancelled); either stops the run, and what is left
 * waits for the next one. Each target gets an equal share of the budget still left when it starts. Each batch runs
 * in its own RetentionBatchScope; a target that fails is logged and skipped, and the others still run, unless the
 * scope itself is broken (RetentionScopeBroken), which fails the run. Each run writes one
 * `retention.cleanup` log line with the rows removed per target and the duration.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionCleanup
{
    /**
     * The job kind of the cleanup, and the message of its log line.
     */
    public const KIND = 'retention.cleanup';

    /**
     * @var RetentionTarget[]
     */
    private $targets;

    /**
     * @var RetentionSettings
     */
    private $settings;

    /**
     * @var RetentionBatchScope
     */
    private $scope;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @var callable Returns the current time in seconds (float).
     */
    private $clock;

    /**
     * @param RetentionTarget[]        $targets
     * @param RetentionSettings        $settings The batch size and the time budget.
     * @param RetentionBatchScope|null $scope    Runs each batch on its own; batches run as they are by default.
     * @param LoggerInterface|null     $logger
     * @param callable|null            $clock    Returns the current time in seconds; microtime(true) by default.
     */
    public function __construct(
        array $targets,
        RetentionSettings $settings,
        ?RetentionBatchScope $scope = null,
        ?LoggerInterface $logger = null,
        ?callable $clock = null
    ) {
        $this->targets = $targets;
        $this->settings = $settings;
        $this->scope = $scope ?? new RetentionBatchScope();
        $this->logger = $logger;
        $this->clock = $clock ?? function () {
            return microtime(true);
        };
    }

    /**
     * @param  \DateTimeImmutable $now
     * @param  callable|null      $proceed Asked before each batch but the first; false stops the run (e.g. the job's lease is lost).
     * @return array removed (rows by target name), failed (error message by target name), stopped (whether the
     *               budget or $proceed cut the run short), durationMs
     */
    public function run(\DateTimeImmutable $now, ?callable $proceed = null): array
    {
        $started = ($this->clock)();
        $deadline = $started + $this->settings->timeBudgetSeconds();
        $batchSize = $this->settings->batchSize();
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $removed = [];
        $failed = [];
        $stopped = false;

        $targets = array_values($this->targets);
        $count = count($targets);
        $first = true;
        foreach ($targets as $index => $target) {
            $name = $target->name();
            $removed[$name] = 0;
            if ($stopped) {
                continue;
            }
            // Each target gets an equal share of what is left of the budget, so one big backlog cannot starve the
            // targets after it; time a target does not use goes to the ones after it.
            $targetStarted = ($this->clock)();
            $shareEnd = $targetStarted + ($deadline - $targetStarted) / ($count - $index);
            $cutoff = $now->modify('-' . $target->periodDays() . ' days');
            while (true) {
                if (!$first && $this->shouldStop($deadline, $proceed)) {
                    $stopped = true;
                    break;
                }
                $first = false;
                try {
                    $deleted = $this->scope->run(function () use ($target, $cutoff, $batchSize) {
                        return $target->deleteBatch($cutoff, $batchSize);
                    });
                } catch (RetentionScopeBroken $broken) {
                    throw $broken;
                } catch (\Throwable $error) {
                    $failed[$name] = $error->getMessage();
                    $this->log('warning', 'retention target failed', [
                        'target' => $name,
                        'error' => $error->getMessage(),
                    ]);
                    break;
                }
                $removed[$name] += $deleted;
                if ($deleted < $batchSize) {
                    break;
                }
                $time = ($this->clock)();
                if ($time >= $shareEnd) {
                    $stopped = $time >= $deadline;
                    break;
                }
            }
        }

        $durationMs = (int) round((($this->clock)() - $started) * 1000);
        $this->log('info', self::KIND, [
            'removed' => $removed,
            'failed' => array_keys($failed),
            'stopped' => $stopped,
            'duration_ms' => $durationMs,
        ]);

        return ['removed' => $removed, 'failed' => $failed, 'stopped' => $stopped, 'durationMs' => $durationMs];
    }

    /**
     * Asked before every batch but the run's first: the budget is spent, or the caller says stop.
     *
     * @param  float         $deadline
     * @param  callable|null $proceed
     * @return bool
     */
    private function shouldStop(float $deadline, ?callable $proceed): bool
    {
        return ($this->clock)() >= $deadline || ($proceed !== null && !$proceed());
    }

    /**
     * @param  string $level
     * @param  string $message
     * @param  array  $context
     * @return void
     */
    private function log(string $level, string $message, array $context): void
    {
        if ($this->logger !== null) {
            $this->logger->{$level}($message, $context);
        }
    }
}
