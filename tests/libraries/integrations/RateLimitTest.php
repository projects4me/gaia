<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\RateLimit;
use PHPUnit\Framework\TestCase;

/**
 * A connector's declared remote limit (Integrations D-011).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RateLimitTest extends TestCase
{
    public function testTheBurstDefaultsToTheCallsPerWindow()
    {
        $limit = new RateLimit(120, 60);

        $this->assertSame([120, 60, 120], [$limit->calls(), $limit->windowSeconds(), $limit->burst()]);
        $this->assertSame(2.0, $limit->refillPerSecond());
        $this->assertSame(10, (new RateLimit(120, 60, 10))->burst());
    }

    public function testValuesOutOfRangeAreRefused()
    {
        foreach ([[0, 60, null], [1, 0, null], [1, 60, 0], [1, 60, RateLimit::MAX_BURST + 1], [RateLimit::MAX_BURST + 1, 60, null]] as $values) {
            try {
                new RateLimit(...$values);
                $this->fail('accepted ' . json_encode($values));
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString('rate limit', $refused->getMessage());
            }
        }
        $this->assertSame(RateLimit::MAX_BURST, (new RateLimit(RateLimit::MAX_BURST, 1))->burst());
    }

    public function testLimitsDeclareNoRateLimitUnlessOneIsAdded()
    {
        $limits = new ConnectorLimits(3, 15, 2);
        $paced = $limits->withRateLimit(new RateLimit(10, 60));

        $this->assertNull($limits->rateLimit(), 'the original is unchanged');
        $this->assertSame(10, $paced->rateLimit()->calls());
        $this->assertSame([3, 15, 2], [$paced->connectTimeoutSeconds(), $paced->totalTimeoutSeconds(), $paced->concurrencyPerConnection()]);
    }
}
