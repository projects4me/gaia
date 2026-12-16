<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Limits\EffectiveLimitsMeta;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\Tests\Models\Behaviors\DynamicModelStub;
use Phalcon\Mvc\ModelInterface;
use PHPUnit\Framework\TestCase;

/**
 * `meta.effectiveLimits` on connection, workflow and workspace resources (Limits D-002), and the LimitScope factories
 * that read a record's override.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EffectiveLimitsMetaTest extends TestCase
{
    protected function setUp(): void
    {
        SystemLimitValues::forget();
    }

    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    private function resolver(array $settings = []): LimitResolver
    {
        return new LimitResolver(LimitCatalog::fromConfig([]), new FakeSystemLimitValues($settings));
    }

    private function record(?string $limits): ModelInterface
    {
        $record = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['readAttribute'])
            ->getMockForAbstractClass();
        $record->method('readAttribute')->willReturnCallback(function ($field) use ($limits) {
            return $field === 'limits' ? $limits : null;
        });

        return $record;
    }

    /**
     * @param array<string, LimitScope> $scopes id => scope
     * @return RecordLimitScopes
     */
    private function scopes(array $scopes): RecordLimitScopes
    {
        $loader = $this->createMock(RecordLimitScopes::class);
        $loader->method('scopes')->willReturnCallback(function ($layer, array $ids) use ($scopes) {
            return array_intersect_key($scopes, array_flip($ids));
        });

        return $loader;
    }

    public function testTheWorkflowFactoryLayersItsWorkspaceUnderItsOwnOverride(): void
    {
        $workspace = $this->record('{"workspace.externalConcurrency": 9, "retry.maxAttempts": 3}');
        $workflow = $this->record('{"workflow.runsPerHour": 50}');
        $scope = LimitScope::forWorkflow($workflow, $workspace);

        $this->assertSame(9, $scope->value(LimitDefinition::LAYER_WORKSPACE, 'workspace.externalConcurrency'));
        $this->assertSame(50, $scope->value(LimitDefinition::LAYER_WORKFLOW, 'workflow.runsPerHour'));
        $this->assertSame(50, $this->resolver()->effective('workflow.runsPerHour', $scope));
        // The workspace layer may not set retry.maxAttempts, so it is ignored.
        $this->assertSame(8, $this->resolver()->effective('retry.maxAttempts', $scope));
    }

    public function testTheConnectionFactoryAddsTheConnectorDefaults(): void
    {
        $scope = LimitScope::forConnection($this->record(null), null, new ConnectorLimits(3, 20));
        $this->assertSame(20, $this->resolver()->effective('external.totalTimeoutSeconds', $scope));

        $scope = LimitScope::forConnection($this->record('{"external.totalTimeoutSeconds": 25}'), null, new ConnectorLimits(3, 20));
        $this->assertSame(25, $this->resolver()->effective('external.totalTimeoutSeconds', $scope));
    }

    public function testAnUnreadableOverrideReadsAsNone(): void
    {
        $this->assertNull(LimitScope::forWorkspace($this->record('[1,2]'))->value(LimitDefinition::LAYER_WORKSPACE, '0'));
    }

    public function testEveryKeyTheLayerAllowsIsShownOnASingleResource(): void
    {
        $meta = new EffectiveLimitsMeta(
            $this->resolver(['workflow.itemsPerRun' => '200']),
            $this->scopes(['w1' => LimitScope::forWorkflow($this->record('{"workflow.runsPerHour": 50}'))])
        );

        $document = $meta->decorateDocument(
            ['data' => ['type' => 'workflow', 'id' => 'w1', 'attributes' => [], 'meta' => ['other' => 1]]],
            'workflow',
            LimitDefinition::LAYER_WORKFLOW
        );

        $this->assertSame(1, $document['data']['meta']['other']);
        $this->assertSame([
            'retry.maxAttempts' => 8,
            'workflow.runsPerHour' => 50,
            'workflow.itemsPerRun' => 200,
            'workflow.processingMinutesPer12h' => 60,
            'chain.maxDepth' => 5,
            'chain.runsPer10Minutes' => 20,
        ], $document['data']['meta']['effectiveLimits']);
    }

    public function testListsAndIncludedResourcesOfOtherTypesAreHandled(): void
    {
        $meta = new EffectiveLimitsMeta(
            $this->resolver(),
            $this->scopes([
                'a' => LimitScope::forWorkspace($this->record('{"workspace.externalConcurrency": 7}')),
                'b' => LimitScope::forWorkspace($this->record(null)),
            ])
        );

        $document = $meta->decorateDocument([
            'data' => [
                ['type' => 'Workspace', 'id' => 'a', 'attributes' => []],
                ['type' => 'Workspace', 'id' => 'b', 'attributes' => []],
                ['type' => 'Workspace', 'id' => 'gone', 'attributes' => []],
            ],
            'included' => [['type' => 'project', 'id' => 'a', 'attributes' => []]],
        ], 'workspace', LimitDefinition::LAYER_WORKSPACE);

        $this->assertSame(['workspace.externalConcurrency' => 7], $document['data'][0]['meta']['effectiveLimits']);
        $this->assertSame(['workspace.externalConcurrency' => 4], $document['data'][1]['meta']['effectiveLimits']);
        $this->assertArrayNotHasKey('meta', $document['data'][2]);
        $this->assertArrayNotHasKey('meta', $document['included'][0]);
    }

    public function testADocumentWithoutTheTypeIsLeftAsItIs(): void
    {
        $loader = $this->createMock(RecordLimitScopes::class);
        $loader->expects($this->never())->method('scopes');
        $document = ['error' => ['code' => 403]];

        $this->assertSame($document, (new EffectiveLimitsMeta($this->resolver(), $loader))->decorateDocument($document, 'workflow', 'workflow'));
    }
}
