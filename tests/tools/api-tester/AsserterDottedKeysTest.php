<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\ApiTester;

use ApiTester\Asserter;
use PHPUnit\Framework\TestCase;

/**
 * jsonEqual reaches a key that itself holds dots, such as a limit key in meta.effectiveLimits.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsserterDottedKeysTest extends TestCase
{
    private function check(array $expects): array
    {
        $json = ['data' => ['meta' => [
            'effectiveLimits' => ['workflow.runsPerHour' => 50, 'chain.maxDepth' => 0],
            'plain' => ['nested' => 'yes'],
        ]]];

        return (new Asserter())->assert($expects, ['status' => 200, 'headers' => '', 'json' => $json]);
    }

    public function testADottedKeyIsFound(): void
    {
        $this->assertSame([], $this->check(['jsonEqual' => [
            'data.meta.effectiveLimits.workflow.runsPerHour' => 50,
            'data.meta.effectiveLimits.chain.maxDepth' => 0,
            'data.meta.plain.nested' => 'yes',
        ]]));
    }

    public function testAMissingOrWrongDottedKeyFails(): void
    {
        $this->assertCount(2, $this->check(['jsonEqual' => [
            'data.meta.effectiveLimits.workflow.runsPerHour' => 51,
            'data.meta.effectiveLimits.workflow.itemsPerRun' => 1,
        ]]));
    }
}
