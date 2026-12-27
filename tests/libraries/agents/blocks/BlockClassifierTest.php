<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockClassifier;
use PHPUnit\Framework\TestCase;

/**
 * Tests BlockClassifier (Agent runtime D-002) with the rules of config/agentblocks.php and the log samples of Talos'
 * classifier tests (dev-tools/talos/tests/test_agamemnon_premise.py).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockClassifierTest extends TestCase
{
    /**
     * @return array[] [reason, signature, detail, rule, class]
     */
    public static function samples(): array
    {
        return [
            'docker starting' => ['run_error', null, 'Docker Desktop is starting...', 'docker_down', 'service_down'],
            'docker pipe' => ['run_error', null, 'error during connect: Get http://%2F%2F.%2Fpipe%2FdockerDesktopLinuxEngine/v1.47/info: '
                . 'open //./pipe/dockerDesktopLinuxEngine: The system cannot find the file specified.', 'docker_down', 'service_down'],
            'docker socket' => ['run_error', null, 'failed to connect: dial unix /var/run/docker.sock: no such file or directory',
                'docker_down', 'service_down'],
            'docker daemon' => ['talos_error', null, 'Cannot connect to the Docker daemon at npipe', 'docker_down', 'service_down'],
            'gaia 502' => ['run_error', 'GET http://gaia-dev/api/v1/issue returned 502', null, 'gaia_5xx', 'service_down'],
            'gateway' => ['run_error', null, 'curl: (22) The requested URL returned error: 503 Service Unavailable', 'gaia_5xx',
                'service_down'],
            'postgres refused' => ['run_error', null, 'SQLSTATE[08006] [7] could not connect to server: Connection refused',
                'postgres_down', 'service_down'],
            'postgres starting' => ['run_error', null, 'FATAL:  the database system is starting up', 'postgres_down',
                'service_down'],
            'runtime restart' => ['agent_blocked', 'the run was interrupted by a Talos restart', null, 'runtime_restart',
                'service_down'],
            'killed build' => ['run_error', null, "npm run build\nKilled\n", 'docker_pressure', 'contention'],
            'exit 137' => ['run_error', null, 'tests exited with code 137', 'docker_pressure', 'contention'],
            'oomkilled' => ['agent_blocked', 'the test runner was killed: container OOMKilled', null, 'docker_pressure',
                'contention'],
            'heap' => ['run_error', null, 'FATAL ERROR: JavaScript heap out of memory', 'docker_pressure', 'contention'],
            'killed after tree changed' => ['run_error', null, "tree changed\nKilled\n", 'docker_pressure', 'contention'],
            'tree changed' => ['agent_blocked', 'tests: tree changed after a parallel run', null, 'test_contention',
                'contention'],
            'no free slot' => ['run_error', null, 'the runner hung, no free slot', 'test_contention', 'contention'],
            'suite timeout' => ['run_error', null, 'the full suite timed out after 60 minutes', 'suite_timeout', 'contention'],
            'bad worktree' => ['run_error', null, 'fatal: not a git repository (or any of the parent directories): .git',
                'bad_worktree', 'broken'],
            'missing tool' => ['run_error', null, 'sh: 1: ember: not found', 'missing_tool', 'broken'],
            'missing module' => ['run_error', null, "ModuleNotFoundError: No module named 'yaml'", 'missing_tool', 'broken'],
            'stale runtime' => ['agent_blocked', 'the runtime copy is stale: run p4m runtime update', null, 'stale_runtime',
                'broken'],
            'migration' => ['run_error', null, 'FAIL test-db: pr4m has 113 tables, pr4m_test 121: seeded before a migration',
                'migration_needed', 'broken'],
            'undefined column' => ['run_error', null, 'SQLSTATE[42703]: Undefined column: 7 ERROR:  column "sponsorId" does not exist',
                'migration_needed', 'broken'],
            'dirty generated' => ['agent_blocked', 'generated files modified', null, 'dirty_generated', 'broken'],
            'base test failed' => ['base_test_failed', null, null, 'base_test_failed', 'broken'],
            'outside the diff' => ['agent_blocked', 'AppUi::Avatar fails locally, a test outside its diff', null,
                'base_test_failed', 'broken'],
            'fails on dev too' => ['agent_blocked', 'the full suite fails on dev too: AvatarTest', null, 'base_test_failed',
                'broken'],
            'diff does not touch' => ['agent_blocked', 'two failures my diff does not touch', null, 'base_test_failed', 'broken'],
            'permission refused' => ['agent_blocked', 'the Bash tool call was denied by the hook', null, 'permission_refused',
                'broken'],
            'permission denied' => ['run_error', null, "mkdir: cannot create directory '/srv/x': Permission denied",
                'permission_refused', 'broken'],
            'killed nothing' => ['run_error', null, 'the skill killed nothing', null, 'other'],
            'needs input' => ['agent_needs_input', 'which design?', null, null, 'other'],
            'merge conflict' => ['agent_blocked', null, 'CONFLICT (content): Merge conflict in a.py', null, 'other'],
            'nothing' => [null, null, null, null, 'other'],
        ];
    }

    /**
     * @dataProvider samples
     */
    public function testEachRuleClassifiesItsSamples($reason, $signature, $detail, $rule, $class)
    {
        $classifier = $this->classifier();

        $this->assertSame($rule, $classifier->ruleName($reason, $signature, $detail));
        $this->assertSame($class, $classifier->classify($reason, $signature, $detail));
    }

    public function testAStructuredReasonWinsOverTheFreeText()
    {
        $log = "error during connect: open //./pipe/dockerDesktopLinuxEngine\nMerge conflict in a.py\nKilled";
        $classifier = $this->classifier();

        $this->assertSame('broken', $classifier->classify('base_test_failed', 'out of memory', $log));
        $this->assertSame('service_down', $classifier->classify('agent_blocked', null, $log));
        $this->assertSame('service_down', $classifier->classify(' Runtime_Restart ', null, 'out of memory'));
    }

    public function testRulesWithoutABlockClassOrWithABadPatternAreSkipped()
    {
        $classifier = new BlockClassifier([
            ['name' => 'unknown', 'class' => 'flaky', 'patterns' => ['boom']],
            ['name' => 'bad', 'class' => 'broken', 'patterns' => ['(unclosed']],
            ['name' => 'tilde', 'class' => 'contention', 'patterns' => ['a~b']],
            'not a rule',
        ]);

        $this->assertSame('other', $classifier->classify(null, 'boom', '(unclosed'));
        $this->assertSame('tilde', $classifier->ruleName(null, 'a~b', null));
    }

    /**
     * @return BlockClassifier
     */
    private function classifier(): BlockClassifier
    {
        $config = [];
        require __DIR__ . '/../../../../config/agentblocks.php';

        return new BlockClassifier($config['agentBlocks']['rules']);
    }
}
