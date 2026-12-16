<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitSettingValidator;
use PHPUnit\Framework\TestCase;

/**
 * What a Settings row of the group `limits` may hold (Limits D-001): empty, or a number of the key's unit within
 * its minimum and maximum.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitSettingValidatorTest extends TestCase
{
    private function validator(array $config = []): LimitSettingValidator
    {
        return new LimitSettingValidator(LimitCatalog::fromConfig($config));
    }

    public function testEmptyMeansTheConfigDefault(): void
    {
        $this->assertNull($this->validator()->problem('retry.maxAttempts', null));
        $this->assertNull($this->validator()->problem('retry.maxAttempts', ''));
        $this->assertNull($this->validator()->problem('retry.maxAttempts', '  '));
    }

    public function testAValueWithinTheRangeIsAccepted(): void
    {
        $this->assertNull($this->validator()->problem('retry.maxAttempts', '20'));
        $this->assertNull($this->validator()->problem('retry.maxAttempts', '1'));
        $this->assertNull($this->validator()->problem('chain.maxDepth', '0'));
        $this->assertNull($this->validator()->problem('backoff.factor', '1.5'));
    }

    public function testAboveTheMaximumIsRefused(): void
    {
        $this->assertSame('retry.maxAttempts must be at most 20.', $this->validator()->problem('retry.maxAttempts', '21'));
    }

    public function testTheEnvironmentMaximumIsTheOneChecked(): void
    {
        $config = ['retry.maxAttempts' => ['default' => null, 'maximum' => '10']];

        $this->assertSame('retry.maxAttempts must be at most 10.', $this->validator($config)->problem('retry.maxAttempts', '11'));
    }

    public function testBelowTheMinimumIsRefused(): void
    {
        $this->assertSame('retry.maxAttempts must be at least 1.', $this->validator()->problem('retry.maxAttempts', '0'));
    }

    public function testNotANumberOfTheUnitIsRefused(): void
    {
        $this->assertSame('external.totalTimeoutSeconds must be a whole number of seconds.', $this->validator()->problem('external.totalTimeoutSeconds', '2.5'));
        $this->assertSame('external.totalTimeoutSeconds must be a whole number of seconds.', $this->validator()->problem('external.totalTimeoutSeconds', 'fast'));
        $this->assertSame('backoff.factor must be a number.', $this->validator()->problem('backoff.factor', 'double'));
    }

    public function testAnUnknownKeyIsRefused(): void
    {
        $this->assertSame('nothing.here is not a known limit.', $this->validator()->problem('nothing.here', '3'));
    }

    public function testAnUnknownKeyCanStillBeCleared(): void
    {
        $this->assertNull($this->validator()->problem('nothing.here', ''));
    }

    public function testAKeyWithNoMaximumTakesAnyValueAboveItsMinimum(): void
    {
        $this->assertNull($this->validator()->problem('queue.ceiling', '5000000'));
    }
}
