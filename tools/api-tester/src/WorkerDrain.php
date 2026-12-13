<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace ApiTester;

/**
 * Runs the durable runtime's `worker drain` for a case's `drain` lanes after
 * its request (Runtime D-009: a request only writes outbox rows; the worker
 * runs the workflows). It runs Gaia's CLI from the checkout the tester runs
 * in, so the tester must run where the API under test runs (the gaia-test
 * container).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package ApiTester
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerDrain
{
    /**
     * @var string The Gaia checkout holding cli.php.
     */
    private $root;

    /**
     * @var callable(string[]): array{int, string} Runs a command; returns its exit code and output.
     */
    private $exec;

    /**
     * @param string        $root The Gaia checkout; the one this tool sits in by default.
     * @param callable|null $exec For tests.
     */
    public function __construct($root = null, $exec = null)
    {
        $this->root = $root ?: dirname(__DIR__, 3);
        $this->exec = $exec ?: static function (array $command) {
            $output = [];
            $code = 0;
            exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $code);

            return [$code, implode("\n", $output)];
        };
    }

    /**
     * @param  mixed $lanes The case's `drain`: a list of lane names.
     * @return string[] Failures; empty when the drain ran.
     */
    public function run($lanes)
    {
        if (!is_array($lanes) || $lanes === []) {
            return ['drain must be a non-empty list of lanes'];
        }
        foreach ($lanes as $lane) {
            if (!is_string($lane) || !preg_match('/^[a-z]+$/', $lane)) {
                return ['drain: invalid lane ' . json_encode($lane)];
            }
        }

        [$code, $output] = ($this->exec)([
            'php', $this->root . '/cli.php', 'worker', 'drain', '--lanes=' . implode(',', $lanes),
        ]);
        if ($code !== 0) {
            return ['worker drain failed (exit ' . $code . '): ' . substr($output, 0, 500)];
        }

        return [];
    }
}
