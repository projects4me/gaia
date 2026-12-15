<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Workflows\ConditionEvaluator;
use Gaia\Libraries\Workflows\ErrorPorts;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\TransformContext;
use Gaia\Libraries\Workflows\WorkflowCatalogVersion;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Filter and Switch conditions written as transform expressions (`{expr}`, Workflows D-017): they route by their
 * boolean, sit beside `{field, operator, value}` conditions, read the run's values, `now` and `vars`, are evaluated
 * with the run's pinned catalog version, and fail the step (non_retryable) with the node path when they fail or do
 * not give a boolean.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformConditionsTest extends TestCase
{
    private const VALUES = [
        'issue' => ['number' => 42, 'status' => 'In Progress', 'priority' => 'High'],
        'workflow' => ['id' => 'wf-1', 'name' => 'Flow', 'version' => 1],
        'run' => ['id' => 'run-1'],
    ];

    private const IS_STARTED = ['expr' => ['eq' => [['field' => 'issue.status'], 'In Progress']]];
    private const IS_NEW = ['expr' => ['eq' => [['field' => 'issue.status'], 'New']]];

    public function testAnExprConditionRoutesAFilter()
    {
        $evaluator = $this->evaluator();

        $this->assertSame('pass', $evaluator->filter(['conditions' => [self::IS_STARTED]], self::VALUES));
        $this->assertSame('fail', $evaluator->filter(['conditions' => [self::IS_NEW]], self::VALUES));
    }

    public function testAnExprConditionSitsBesideAFieldCondition()
    {
        $evaluator = $this->evaluator();
        $isHigh = ['field' => 'issue.priority', 'operator' => 'equals', 'value' => 'High'];
        $isLow = ['field' => 'issue.priority', 'operator' => 'equals', 'value' => 'Low'];

        $this->assertSame('pass', $evaluator->filter(['conditions' => [$isHigh, self::IS_STARTED]], self::VALUES));
        $this->assertSame('fail', $evaluator->filter(['conditions' => [$isLow, self::IS_STARTED]], self::VALUES));
    }

    public function testAnExprConditionRoutesASwitchCase()
    {
        $evaluator = $this->evaluator();
        $big = ['expr' => ['and' => [self::IS_STARTED['expr'], ['gt' => [['field' => 'issue.number'], 40]]]]];

        $this->assertSame('big', $evaluator->switchPort(['cases' => [
            ['key' => 'new', 'conditions' => [self::IS_NEW]],
            ['key' => 'big', 'conditions' => [$big]],
        ]], self::VALUES));
        $this->assertSame('default', $evaluator->switchPort(['cases' => [
            ['key' => 'new', 'conditions' => [self::IS_NEW]],
        ]], self::VALUES));
    }

    public function testANonBooleanResultFailsTheStepWithItsPath()
    {
        try {
            $this->evaluator()->switchPort(['cases' => [
                ['key' => 'new', 'conditions' => [self::IS_NEW]],
                ['key' => 'odd', 'conditions' => [['expr' => ['field' => 'issue.number']]]],
            ]], self::VALUES);
            $this->fail('A non-boolean condition must fail the step');
        } catch (WorkflowStepException $e) {
            $this->assertSame(
                'cases[1].conditions[0].expr: type_mismatch: The condition must give a boolean, not integer',
                $e->getMessage()
            );
            $this->assertSame(ErrorPorts::NON_RETRYABLE, ErrorPorts::classOf($e));
        }
    }

    public function testATransformErrorFailsTheStepWithTheNodePath()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('conditions[1].expr.and[1].nope: unknown_function:');

        $this->evaluator()->filter(['conditions' => [
            self::IS_STARTED,
            ['expr' => ['and' => [true, ['nope' => []]]]],
        ]], self::VALUES);
    }

    public function testTheContextHoldsTheValuesNowAndVars()
    {
        $now = new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('Asia/Karachi'));
        $transform = new TransformContext(self::VALUES, $now);

        $this->assertSame('2026-12-15T05:00:00Z', $transform->context()['now']);
        $this->assertSame([], $transform->context()['vars']);
        $this->assertSame('In Progress', $transform->evaluate(['field' => 'issue.status'], 'x'));
        $this->assertSame('run-1', $transform->evaluate(['field' => 'run.id'], 'x'));
        $this->assertTrue($transform->condition(['eq' => [['field' => 'now'], '2026-12-15T05:00:00Z']], 'x'));
    }

    public function testARunEvaluatesWithItsPinnedCatalogVersion()
    {
        $run = ['id' => 'run-1', 'workflowId' => 'wf-1', 'workflowVersion' => 3, 'workflowVersionId' => 'version-3'];
        $context = RunContext::forRun($run, ['name' => 'Flow', 'ownerId' => 'u', 'createdUser' => 'u'], []);
        $catalogs = new class () extends WorkflowCatalogVersion {
            public $asked = [];

            public function forVersion(?string $versionId): int
            {
                $this->asked[] = $versionId;

                return TransformCatalog::VERSION + 1;
            }
        };

        $this->assertSame('version-3', $context->versionId);
        try {
            TransformContext::forRun($context, $catalogs)->condition(true, 'conditions[0].expr');
            $this->fail('An unknown pinned catalog version must fail the step');
        } catch (WorkflowStepException $e) {
            $this->assertStringStartsWith('conditions[0].expr: unknown_catalog_version:', $e->getMessage());
        }
        $this->assertSame(['version-3'], $catalogs->asked);
    }

    public function testADraftRunHasNoPinnedVersion()
    {
        $run = ['id' => 'run-1', 'workflowId' => 'wf-1', 'workflowVersion' => 0, 'workflowVersionId' => ''];

        $this->assertNull(RunContext::forRun($run, null, [])->versionId);
        $this->assertTrue((new TransformContext([]))->condition(true, 'x'));
    }

    private function evaluator()
    {
        return new ConditionEvaluator(new ExpressionResolver());
    }
}
