<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Libraries\Limits\UnknownLimit;
use PHPUnit\Framework\TestCase;

/**
 * The layered resolver (Limits D-001): config default → Settings → connector → workspace → connection → workflow →
 * job kind, layers a key does not allow ignored, invalid values ignored, the result capped by the maximum, and the
 * Settings values cached for 30 s.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitResolverTest extends TestCase
{
    protected function setUp(): void
    {
        SystemLimitValues::forget();
    }

    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    private function resolver(array $settings = [], array $config = [], ?callable $now = null): LimitResolver
    {
        // The Settings values are cached per process; each resolver here starts from its own rows.
        SystemLimitValues::forget();

        return new LimitResolver(LimitCatalog::fromConfig($config), new FakeSystemLimitValues($settings, $now));
    }

    public function testNoLayerGivesTheDocumentedDefault(): void
    {
        $this->assertSame(15, $this->resolver()->effective('external.totalTimeoutSeconds'));
        $this->assertSame(2, $this->resolver()->effective('backoff.factor'));
    }

    public function testTheEnvironmentDefaultReplacesTheDocumentedOne(): void
    {
        $config = ['external.totalTimeoutSeconds' => ['default' => '20', 'maximum' => null]];

        $this->assertSame(20, $this->resolver([], $config)->effective('external.totalTimeoutSeconds'));
    }

    public function testTheSettingsRowOverridesTheConfigDefault(): void
    {
        $config = ['external.totalTimeoutSeconds' => ['default' => '20', 'maximum' => null]];

        $this->assertSame(25, $this->resolver(['external.totalTimeoutSeconds' => '25'], $config)->effective('external.totalTimeoutSeconds'));
    }

    public function testTheConnectorDefaultOverridesTheSettingsRow(): void
    {
        $scope = LimitScope::system()->withConnector(['external.totalTimeoutSeconds' => 12]);

        $this->assertSame(12, $this->resolver(['external.totalTimeoutSeconds' => '25'])->effective('external.totalTimeoutSeconds', $scope));
    }

    public function testTheConnectionOverridesTheConnectorDefault(): void
    {
        $scope = LimitScope::system()
            ->withConnector(['external.totalTimeoutSeconds' => 12])
            ->withConnection(['external.totalTimeoutSeconds' => 8]);

        $this->assertSame(8, $this->resolver(['external.totalTimeoutSeconds' => '25'])->effective('external.totalTimeoutSeconds', $scope));
    }

    public function testTheWorkflowOverridesTheConnectorDefault(): void
    {
        $scope = LimitScope::system()
            ->withWorkflow(['retry.maxAttempts' => 3])
            ->withConnector(['retry.maxAttempts' => 12]);

        $this->assertSame(3, $this->resolver(['retry.maxAttempts' => '10'])->effective('retry.maxAttempts', $scope));
    }

    public function testTheWorkspaceOverridesTheSettingsRow(): void
    {
        $scope = LimitScope::system()->withWorkspace(['workspace.externalConcurrency' => 6]);

        $this->assertSame(6, $this->resolver(['workspace.externalConcurrency' => '3'])->effective('workspace.externalConcurrency', $scope));
    }

    public function testTheJobKindOverridesTheSettingsRow(): void
    {
        $scope = LimitScope::system()->withJobKind(['job.timeBudgetSeconds' => 120]);

        $this->assertSame(120, $this->resolver(['job.timeBudgetSeconds' => '90'])->effective('job.timeBudgetSeconds', $scope));
    }

    public function testALayerTheKeyDoesNotAllowIsIgnored(): void
    {
        // external.connectTimeoutSeconds may be set by the connector only; connection.concurrency by the connector
        // and the connection, not by the workflow.
        $scope = LimitScope::system()
            ->withConnection(['external.connectTimeoutSeconds' => 1])
            ->withWorkflow(['external.connectTimeoutSeconds' => 2, 'connection.concurrency' => 9])
            ->withConnector(['connection.concurrency' => 7]);
        $resolver = $this->resolver(['external.connectTimeoutSeconds' => '4']);

        $this->assertSame(4, $resolver->effective('external.connectTimeoutSeconds', $scope));
        $this->assertSame(7, $resolver->effective('connection.concurrency', $scope));
    }

    public function testAnInvalidLayerValueIsIgnored(): void
    {
        $scope = LimitScope::system()
            ->withConnector(['external.totalTimeoutSeconds' => 'soon'])
            ->withConnection(['external.totalTimeoutSeconds' => 0]);

        $this->assertSame(25, $this->resolver(['external.totalTimeoutSeconds' => '25'])->effective('external.totalTimeoutSeconds', $scope));
        $this->assertSame(15, $this->resolver(['external.totalTimeoutSeconds' => '2.5'])->effective('external.totalTimeoutSeconds'));
    }

    public function testTheResultIsCappedByTheMaximum(): void
    {
        $scope = LimitScope::system()->withConnection(['external.totalTimeoutSeconds' => 90]);

        $this->assertSame(30, $this->resolver()->effective('external.totalTimeoutSeconds', $scope));
        $this->assertSame(30, $this->resolver(['external.totalTimeoutSeconds' => '45'])->effective('external.totalTimeoutSeconds'));
    }

    public function testTheEnvironmentMaximumCapsEveryLayer(): void
    {
        $config = ['external.totalTimeoutSeconds' => ['default' => null, 'maximum' => '10']];
        $scope = LimitScope::system()->withConnection(['external.totalTimeoutSeconds' => 25]);

        $this->assertSame(10, $this->resolver([], $config)->effective('external.totalTimeoutSeconds'));
        $this->assertSame(10, $this->resolver([], $config)->effective('external.totalTimeoutSeconds', $scope));
    }

    public function testAKeyWithNoMaximumIsNotCapped(): void
    {
        $this->assertSame(900000, $this->resolver(['queue.ceiling' => '900000'])->effective('queue.ceiling'));
    }

    public function testTheConnectorLimitsAreTheConnectorLayer(): void
    {
        $scope = LimitScope::system()->withConnectorLimits(new ConnectorLimits(5, 20, 4, [], 2048));
        $resolver = $this->resolver();

        $this->assertSame(5, $resolver->effective('external.connectTimeoutSeconds', $scope));
        $this->assertSame(20, $resolver->effective('external.totalTimeoutSeconds', $scope));
        $this->assertSame(2048, $resolver->effective('inbound.payloadBytes', $scope));
        $this->assertSame(4, $resolver->effective('connection.concurrency', $scope));
    }

    public function testAFactorTakesFractions(): void
    {
        $this->assertSame(1.5, $this->resolver(['backoff.factor' => '1.5'])->effective('backoff.factor'));
    }

    public function testSystemValueUsesTheGivenRowValueNotTheCache(): void
    {
        $resolver = $this->resolver(['external.totalTimeoutSeconds' => '25']);

        $this->assertSame(18, $resolver->systemValue('external.totalTimeoutSeconds', '18'));
        $this->assertSame(15, $resolver->systemValue('external.totalTimeoutSeconds', null));
    }

    public function testAnUnknownKeyIsRefused(): void
    {
        $this->expectException(UnknownLimit::class);

        $this->resolver()->effective('nothing.here');
    }

    public function testSettingsAreReadAgainOnlyAfterThirtySeconds(): void
    {
        $now = 1000.0;
        $values = new FakeSystemLimitValues(['retry.maxAttempts' => '3'], function () use (&$now) {
            return $now;
        });
        $resolver = new LimitResolver(LimitCatalog::documented(), $values);

        $this->assertSame(3, $resolver->effective('retry.maxAttempts'));
        $values->rows = ['retry.maxAttempts' => '6'];
        $now += 29;
        $this->assertSame(3, $resolver->effective('retry.maxAttempts'));
        $now += 1;
        $this->assertSame(6, $resolver->effective('retry.maxAttempts'));
        $this->assertSame(2, $values->reads);
    }

    public function testForgetMakesTheNextReadFresh(): void
    {
        $values = new FakeSystemLimitValues(['retry.maxAttempts' => '3']);
        $resolver = new LimitResolver(LimitCatalog::documented(), $values);

        $this->assertSame(3, $resolver->effective('retry.maxAttempts'));
        $values->rows = ['retry.maxAttempts' => '6'];
        SystemLimitValues::forget();
        $this->assertSame(6, $resolver->effective('retry.maxAttempts'));
    }
}
