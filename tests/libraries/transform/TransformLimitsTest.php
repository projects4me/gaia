<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\TransformLimits;
use PHPUnit\Framework\TestCase;

/**
 * Tests reading the transform limits from configuration (Transform doc §5).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformLimitsTest extends TestCase
{
    /**
     * @return void
     */
    public function testDefaultsAreTheDocsValues(): void
    {
        $this->assertSame(
            ['maxNodes' => 500, 'maxSteps' => 10000, 'maxListLength' => 1000, 'maxOutputBytes' => 262144],
            (new TransformLimits())->toArray()
        );
    }

    /**
     * @return void
     */
    public function testReadsConfiguredValuesAndIgnoresInvalidOnes(): void
    {
        $limits = new TransformLimits(['maxNodes' => '50', 'maxSteps' => false, 'maxListLength' => 0, 'maxOutputBytes' => 'x']);

        $this->assertSame(
            ['maxNodes' => 50, 'maxSteps' => 10000, 'maxListLength' => 1000, 'maxOutputBytes' => 262144],
            $limits->toArray()
        );
    }

    /**
     * @return void
     */
    public function testReplacesSomeLimits(): void
    {
        $limits = (new TransformLimits(['maxNodes' => 50]))->with(['maxSteps' => 7]);

        $this->assertSame(50, $limits->maxNodes());
        $this->assertSame(7, $limits->maxSteps());
    }

    /**
     * @return void
     */
    public function testReadsTheLoadedSettings(): void
    {
        global $settings;
        $saved = $settings;
        $settings = new \Phalcon\Config\Config(['transform' => ['maxListLength' => '20']]);
        try {
            $this->assertSame(20, TransformLimits::fromSettings()->maxListLength());
        } finally {
            $settings = $saved;
        }
    }
}
