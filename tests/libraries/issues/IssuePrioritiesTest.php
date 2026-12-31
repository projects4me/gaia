<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Issues;

use Gaia\Libraries\Issues\IssuePriorities;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IssuePriorities: the ordered catalog and the normalisation of keys and labels.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssuePrioritiesTest extends TestCase
{
    /**
     * @return void
     */
    public function testListsTheFivePrioritiesInOrderWithLabels()
    {
        $all = (new IssuePriorities())->all();

        $this->assertSame(['blocker', 'critical', 'high', 'medium', 'low'], array_column($all, 'key'));
        $this->assertSame(['Blocker', 'Critical', 'High', 'Medium', 'Low'], array_column($all, 'label'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($all, 'sortOrder'));
    }

    /**
     * @return void
     */
    public function testTheDefaultIsMedium()
    {
        $this->assertSame('medium', IssuePriorities::DEFAULT);
        $this->assertNotNull((new IssuePriorities())->normalise(IssuePriorities::DEFAULT));
    }

    /**
     * @return void
     */
    public function testFindReturnsOneByKeyAndNullForOthers()
    {
        $catalog = new IssuePriorities();
        $this->assertSame(array('key' => 'high', 'label' => 'High', 'sortOrder' => 3), $catalog->find('high'));
        $this->assertNull($catalog->find('urgent'));
        $this->assertNull($catalog->find('High'));
    }

    /**
     * @return array[]
     */
    public static function normaliseProvider(): array
    {
        return array(
            'key' => array('high', 'high'),
            'label' => array('Medium', 'medium'),
            'blocker label' => array('Blocker', 'blocker'),
            'unknown' => array('Urgent', null),
            'empty' => array('', null),
            'null' => array(null, null),
            'array' => array(array('high'), null),
            'int' => array(3, null),
            'wrong case key' => array('HIGH', null),
            'padded label' => array('medium ', null),
        );
    }

    /**
     * @dataProvider normaliseProvider
     * @param mixed       $value
     * @param string|null $expected
     * @return void
     */
    public function testNormalise($value, ?string $expected)
    {
        $this->assertSame($expected, (new IssuePriorities())->normalise($value));
    }
}
