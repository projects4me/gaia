<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Carries a loop-over step on when one of its child runs ended (Workflows D-012), in the ending run's transaction:
 * the waiting step's row is locked (so sibling ends take turns), the child's result recorded in the step's `loop`
 * outputs once (by its index), and the next item's child run launched (RunLauncher) while items are left, so the loop
 * keeps the same number of child runs in flight. Once every item's child ended the step's outputs drop the loop's
 * working state and the caller is told to resume it: by `done` with `outputs` (the children's outputs in item
 * order), or by `failed` when any child failed, with `outputs` (null for the failed ones) and `error.message`. A step
 * no longer waiting (cancelled) is left alone.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoopProgress
{
    /**
     * The loop's working state, dropped from the step's outputs once every child ended.
     */
    private const WORKING = ['items', 'next', 'results', 'call'];

    /**
     * The savepoint a child launch runs under.
     */
    private const SAVEPOINT = 'loop_launch';

    /**
     * @var AdapterInterface|null Gaia's shared `db` when null.
     */
    private $db;

    /**
     * @var RunLauncher|null Built on first use, on the same connection.
     */
    private $launcher;

    /**
     * @param AdapterInterface|null $db       The connection of the ending run's transaction.
     * @param RunLauncher|null      $launcher Launches the next child run on that connection.
     */
    public function __construct(?AdapterInterface $db = null, ?RunLauncher $launcher = null)
    {
        $this->db = $db;
        $this->launcher = $launcher;
    }

    /**
     * Records a child run's end on its loop step.
     *
     * @param  string $stepId    The waiting loop step.
     * @param  int    $index     The child's item index.
     * @param  bool   $completed Whether the child completed.
     * @param  array  $outputs   The child's outputs when it completed.
     * @param  string $error     Why it did not.
     * @return array|null [port, outputs] to resume the step with once every child ended; null while some run.
     */
    public function childEnded($stepId, int $index, bool $completed, array $outputs, string $error)
    {
        $row = $this->db()->fetchOne(
            'SELECT status, outputs FROM workflow_run_steps WHERE id = ? FOR UPDATE',
            Enum::FETCH_ASSOC,
            [(string) $stepId]
        );
        $state = $row ? json_decode((string) $row['outputs'], true) : null;
        $loop = is_array($state) ? ($state[LoopOver::KEY] ?? null) : null;
        if (!$row || $row['status'] !== RunStatus::WAITING || !is_array($loop) || !isset($loop['call'])) {
            return null;
        }
        $results = is_array($loop['results'] ?? null) ? $loop['results'] : [];
        if (isset($results[$index])) {
            return null;
        }
        $results[$index] = $completed ? ['outputs' => $outputs] : ['error' => $error];
        $count = (int) $loop['count'];
        $next = (int) $loop['next'];
        // The next item's child is launched under a savepoint; one that cannot be launched counts as a failed
        // item (its index recorded) and the loop tries the item after it, so the loop always reaches its end.
        while ($next < $count) {
            $launchError = $this->launch($loop, $next);
            $next++;
            if ($launchError === null) {
                break;
            }
            $results[$next - 1] = ['error' => $launchError];
        }
        $loop['results'] = $results;
        $loop['next'] = $next;
        $done = count($results) >= $count;
        if ($done) {
            $loop = array_diff_key($loop, array_flip(self::WORKING));
        }
        $state[LoopOver::KEY] = $loop;
        $now = RunJournal::now();
        $this->db()->execute(
            'UPDATE workflow_run_steps SET outputs = ?, "dateModified" = ? WHERE id = ?',
            [json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), $now, (string) $stepId]
        );

        return $done ? self::answer($results, $count) : null;
    }

    /**
     * Launches the child run of one item under a savepoint, so a refused launch (a retired version, a depth or budget
     * limit, a failed insert) rolls back only itself and leaves the ending run's transaction usable.
     *
     * @param  array $loop  The loop's working state.
     * @param  int   $index The item to launch.
     * @return string|null Why the child could not be launched; null when it was.
     */
    private function launch(array $loop, int $index)
    {
        $this->db()->execute('SAVEPOINT ' . self::SAVEPOINT);
        try {
            $refusal = (new WorkflowBudget($this->db()))->refusal((string) ($loop['call']['workflowId'] ?? ''));
            if ($refusal !== null) {
                throw new WorkflowStepException("The called workflow was not started ({$refusal}).");
            }
            $this->launcher()->call(LoopOver::child($loop['call'], $index, $loop['items'][$index] ?? null));
        } catch (\Throwable $e) {
            $this->db()->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            $this->db()->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);

            return 'The item\'s run could not be started: ' . $e->getMessage();
        }
        $this->db()->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);

        return null;
    }

    /**
     * The port and outputs of a loop whose children all ended.
     *
     * @param  array $results index => {outputs} or {error}
     * @param  int   $count
     * @return array [port, outputs]
     */
    private static function answer(array $results, int $count)
    {
        $outputs = [];
        $failed = [];
        for ($index = 0; $index < $count; $index++) {
            $result = $results[$index] ?? ['error' => SubProcessReturn::FAILED_MESSAGE];
            if (array_key_exists('error', $result)) {
                $failed[$index] = (string) $result['error'];
                $outputs[] = null;
            } else {
                $outputs[] = $result['outputs'];
            }
        }
        if ($failed === []) {
            return [NodeKindCatalog::SUB_PROCESS_DONE, [LoopOver::OUTPUTS => $outputs]];
        }
        reset($failed);
        $first = key($failed);
        $message = count($failed) . " of {$count} items failed; item {$first}: {$failed[$first]}";

        return [
            NodeKindCatalog::SUB_PROCESS_FAILED,
            [LoopOver::OUTPUTS => $outputs, 'error' => ['message' => $message]],
        ];
    }

    /**
     * @return RunLauncher
     */
    private function launcher()
    {
        if ($this->launcher === null) {
            $this->launcher = new RunLauncher($this->db(), new PostgresJobQueue($this->db(), RuntimeConfig::fromSettings()));
        }

        return $this->launcher;
    }

    /**
     * @return AdapterInterface
     */
    private function db()
    {
        if ($this->db === null) {
            $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        }

        return $this->db;
    }
}
