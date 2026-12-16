<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use PHPUnit\Framework\TestCase;

/**
 * The limits catalog (Limits D-001): the documented values of §3, the environment's defaults and maximums from
 * config/limits.php, and that config/limits.php and the Settings seed name every key.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitCatalogTest extends TestCase
{
    public function testDocumentedValuesFollowTheDoc(): void
    {
        $catalog = LimitCatalog::documented();

        $total = $catalog->get('external.totalTimeoutSeconds');
        $this->assertSame([15, 30, ['system', 'connector', 'connection']], [$total->default(), $total->maximum(), $total->overridableBy()]);

        $backoff = $catalog->get('backoff.maxSeconds');
        $this->assertSame([900, 3600], [$backoff->default(), $backoff->maximum()]);

        $processing = $catalog->get('workflow.processingMinutesPer12h');
        $this->assertSame([60, 360, 'minutes'], [$processing->default(), $processing->maximum(), $processing->unit()]);

        $queue = $catalog->get('queue.ceiling');
        $this->assertSame([50000, null, ['system']], [$queue->default(), $queue->maximum(), $queue->overridableBy()]);
    }

    public function testEveryKeyAllowsTheSystemLayer(): void
    {
        foreach (LimitCatalog::documented()->all() as $definition) {
            $this->assertTrue($definition->allows(LimitDefinition::LAYER_SYSTEM), $definition->key());
        }
    }

    public function testEnvNamesSplitCamelCaseAndDots(): void
    {
        $this->assertSame('LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS', LimitCatalog::envName('external.totalTimeoutSeconds'));
        $this->assertSame('LIMIT_BACKPRESSURE_WEB_P95_MS', LimitCatalog::envName('backpressure.webP95Ms'));
        $this->assertSame('LIMIT_WORKFLOW_PROCESSING_MINUTES_PER12H', LimitCatalog::envName('workflow.processingMinutesPer12h'));
    }

    public function testTheEnvironmentSetsTheDefaultAndMaximum(): void
    {
        $catalog = LimitCatalog::fromConfig(['retry.maxAttempts' => ['default' => '12', 'maximum' => '40']]);

        $this->assertSame(12, $catalog->get('retry.maxAttempts')->default());
        $this->assertSame(40, $catalog->get('retry.maxAttempts')->maximum());
        $this->assertSame(15, $catalog->get('external.totalTimeoutSeconds')->default());
    }

    public function testADefaultAboveTheEnvironmentMaximumIsLowered(): void
    {
        $catalog = LimitCatalog::fromConfig(['retry.maxAttempts' => ['default' => null, 'maximum' => '5']]);

        $this->assertSame(5, $catalog->get('retry.maxAttempts')->default());
        $this->assertSame(5, $catalog->get('retry.maxAttempts')->maximum());
    }

    public function testInvalidEnvironmentValuesAreIgnored(): void
    {
        $catalog = LimitCatalog::fromConfig(['retry.maxAttempts' => ['default' => 'many', 'maximum' => '0']]);

        $this->assertSame(8, $catalog->get('retry.maxAttempts')->default());
        $this->assertSame(20, $catalog->get('retry.maxAttempts')->maximum());
    }

    public function testConfigReadsEveryKeyFromItsEnvironmentVariables(): void
    {
        putenv('LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS=21');
        putenv('LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS_MAX=25');
        try {
            $config = [];
            $config = (static function () use ($config) {
                return require dirname(__DIR__, 3) . '/config/limits.php';
            })();
        } finally {
            putenv('LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS');
            putenv('LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS_MAX');
        }

        $this->assertSame(LimitCatalog::documented()->keys(), array_keys($config['limits']));
        $this->assertSame(['default' => '21', 'maximum' => '25'], $config['limits']['external.totalTimeoutSeconds']);
        $this->assertSame(['default' => null, 'maximum' => null], $config['limits']['retry.maxAttempts']);
    }

    public function testTheSettingsSeedHasARowPerKey(): void
    {
        $seed = file_get_contents(dirname(__DIR__, 3) . '/db/seeds/settings.sql');
        preg_match_all("/'([a-zA-Z0-9.]+)', 'limits'/", $seed, $matches);

        $this->assertSame(LimitCatalog::documented()->keys(), $matches[1]);
    }
}
