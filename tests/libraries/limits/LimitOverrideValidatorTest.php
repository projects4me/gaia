<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitOverrides;
use Gaia\Libraries\Limits\LimitOverrideValidator;
use PHPUnit\Framework\TestCase;

/**
 * The `limits` override of a record (Limits D-002): an object of catalog keys the layer may set, each a number within
 * the key's range; read leniently and stored sorted, null when empty.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitOverrideValidatorTest extends TestCase
{
    private function problem(string $layer, $raw): ?string
    {
        return (new LimitOverrideValidator(LimitCatalog::fromConfig([])))->problem($layer, $raw);
    }

    public function testEmptyValuesOverrideNothing(): void
    {
        foreach ([null, '', '  ', '{}', [], new \stdClass()] as $raw) {
            $this->assertNull($this->problem(LimitDefinition::LAYER_WORKFLOW, $raw));
        }
    }

    public function testAValidOverrideOfEachLayer(): void
    {
        $this->assertNull($this->problem(LimitDefinition::LAYER_WORKFLOW, '{"workflow.runsPerHour": 50, "chain.maxDepth": 0}'));
        $this->assertNull($this->problem(LimitDefinition::LAYER_CONNECTION, ['connection.concurrency' => 3]));
        $this->assertNull($this->problem(LimitDefinition::LAYER_WORKSPACE, (object) ['workspace.externalConcurrency' => 20]));
    }

    public function testOnlyAnObjectIsAccepted(): void
    {
        foreach (['[]', '[1]', '5', '"x"', '{bad', [1, 2], 7, true] as $raw) {
            $this->assertSame(LimitOverrideValidator::NOT_AN_OBJECT, $this->problem(LimitDefinition::LAYER_WORKFLOW, $raw), var_export($raw, true));
        }
    }

    public function testAnUnknownKeyIsNamed(): void
    {
        $this->assertSame(
            'limits: workflow.nope is not a known limit.',
            $this->problem(LimitDefinition::LAYER_WORKFLOW, '{"workflow.nope": 1}')
        );
    }

    public function testAKeyTheLayerMayNotSetIsNamed(): void
    {
        $this->assertSame(
            'limits: connection.concurrency cannot be set on a workflow.',
            $this->problem(LimitDefinition::LAYER_WORKFLOW, '{"connection.concurrency": 1}')
        );
        $this->assertSame(
            'limits: queue.ceiling cannot be set on a workspace.',
            $this->problem(LimitDefinition::LAYER_WORKSPACE, '{"queue.ceiling": 1}')
        );
    }

    public function testValuesMustBeNumbersInRange(): void
    {
        $layer = LimitDefinition::LAYER_WORKFLOW;
        $this->assertSame('limits: workflow.runsPerHour must be a number.', $this->problem($layer, '{"workflow.runsPerHour": "50"}'));
        $this->assertSame('limits: workflow.runsPerHour must be a number.', $this->problem($layer, '{"workflow.runsPerHour": null}'));
        $this->assertSame('limits: workflow.runsPerHour must be at most 10000.', $this->problem($layer, '{"workflow.runsPerHour": 10001}'));
        $this->assertSame('limits: workflow.runsPerHour must be at least 1.', $this->problem($layer, '{"workflow.runsPerHour": 0}'));
        $this->assertSame('limits: workflow.runsPerHour must be a whole number of count.', $this->problem($layer, '{"workflow.runsPerHour": 1.5}'));
    }

    public function testReadIsLenientAndEncodeNormalises(): void
    {
        $this->assertSame([], LimitOverrides::read('not json'));
        $this->assertSame(['a' => 1], LimitOverrides::read('{"a":1}'));
        $this->assertNull(LimitOverrides::encode([]));
        $this->assertSame('{"a":1,"b":2.0}', LimitOverrides::encode(['b' => 2.0, 'a' => 1]));
    }
}
