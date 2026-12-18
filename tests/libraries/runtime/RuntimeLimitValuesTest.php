<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\RuntimeLimitValues;
use PHPUnit\Framework\TestCase;

/**
 * The runtime settings that are limits of the catalog (Limits D-003).
 */
class RuntimeLimitValuesTest extends TestCase
{
    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    public function testTheDocumentedDefaultsApplyWithNothingSet()
    {
        $config = new RuntimeConfig(RuntimeLimitValues::apply([], $this->resolver()));

        $this->assertSame(60, $config->leaseSeconds());
        $this->assertSame(60, $config->timeBudgetSeconds('any.kind'));
        $this->assertSame(1000, $config->loopMaxItems());
        $retry = $config->retry('any.kind');
        $this->assertSame([2, 2.0, 900, 8, 86400], [
            $retry->baseSeconds(), $retry->factor(), $retry->maxBackoffSeconds(), $retry->maxAttempts(), $retry->windowSeconds(),
        ]);
        $this->assertSame(['maxAttempts' => 20, 'baseSeconds' => 3600, 'maxBackoffSeconds' => 3600], $config->retryLimits());
    }

    public function testASettingValueChangesTheEffectiveValueAndIsCapped()
    {
        $resolver = $this->resolver([
            'lease.durationSeconds' => '90',
            'retry.maxAttempts' => '5',
            'workflow.itemsPerRun' => '99999',
        ]);
        $config = new RuntimeConfig(RuntimeLimitValues::apply([], $resolver));

        $this->assertSame(90, $config->leaseSeconds());
        $this->assertSame(5, $config->retry('any.kind')->maxAttempts());
        $this->assertSame(10000, $config->loopMaxItems(), 'capped at the maximum');
    }

    public function testAJobKindBudgetIsTheJobKindLayerCappedAtTheMaximum()
    {
        $config = new RuntimeConfig(RuntimeLimitValues::apply(
            ['timeBudgets' => ['integration.poll' => 120, 'slow.kind' => 9000]],
            $this->resolver()
        ));

        $this->assertSame(120, $config->timeBudgetSeconds('integration.poll'));
        $this->assertSame(300, $config->timeBudgetSeconds('slow.kind'));
        $this->assertSame(60, $config->timeBudgetSeconds('other'));
    }

    private function resolver(array $saved = []): LimitResolver
    {
        $values = new class ($saved) extends SystemLimitValues {
            private $saved;

            public function __construct(array $saved)
            {
                parent::__construct();
                $this->saved = $saved;
            }

            protected function load(): array
            {
                return $this->saved;
            }
        };
        SystemLimitValues::forget();

        return new LimitResolver(LimitCatalog::documented(), $values);
    }
}
