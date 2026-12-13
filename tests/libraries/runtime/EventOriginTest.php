<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\EventOrigin;
use PHPUnit\Framework\TestCase;

/**
 * Tests EventOrigin: its stored shape and the values it refuses.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventOriginTest extends TestCase
{
    public function testAPersonStartsAnEmptyChainAtDepthZero(): void
    {
        $this->assertSame(
            ['type' => 'person', 'id' => 'user-1', 'chain' => [], 'depth' => 0],
            EventOrigin::person('user-1')->toArray()
        );
    }

    public function testARunKeepsItsChainInOrder(): void
    {
        $origin = new EventOrigin(EventOrigin::TYPE_RUN, 'run-2', ['run-1', 'run-2'], 2);

        $this->assertSame(['run-1', 'run-2'], $origin->chain());
        $this->assertSame(2, $origin->depth());
    }

    public function testItRefusesValuesOutOfShape(): void
    {
        foreach (self::refused() as $case => [$type, $id, $chain, $depth]) {
            try {
                new EventOrigin($type, $id, $chain, $depth);
                $this->fail("EventOrigin took a value out of shape: {$case}.");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    private static function refused(): array
    {
        return [
            'unknown type' => ['robot', 'x', [], 0],
            'empty id' => ['person', '', [], 0],
            'non-string run id' => ['run', 'run-1', [7], 1],
            'negative depth' => ['run', 'run-1', [], -1],
        ];
    }
}
