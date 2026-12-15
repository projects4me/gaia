<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeConfigRules;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * Settings that take a brace expression also take a transform expression tree `{expr}` (Workflows D-018): the tree is
 * checked on save, resolves with its type, and braces keep working.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformSettingsTest extends TestCase
{
    private const VALUES = ['issue' => ['number' => 42, 'subtasks' => [1, 2], 'subject' => 'Fix']];
    private const SUM = ['expr' => ['upper' => [['field' => 'issue.subject']]]];
    private const BAD = ['expr' => ['nope' => [1]]];

    public function testATreeResolvesWithItsType()
    {
        $resolver = new ExpressionResolver();

        $this->assertSame('FIX', $resolver->resolve(self::SUM, self::VALUES));
        $this->assertSame(42, $resolver->resolve(['expr' => ['field' => 'issue.number']], self::VALUES));
        $this->assertSame([1, 2], $resolver->resolve(['expr' => ['field' => 'issue.subtasks']], self::VALUES));
    }

    public function testBracesAndLiteralObjectsKeepWorking()
    {
        $resolver = new ExpressionResolver();

        $this->assertSame(42, $resolver->resolve('{issue.number}', self::VALUES));
        $this->assertSame('Fix #42', $resolver->resolve('Fix #{issue.number}', self::VALUES));
        $this->assertSame(['a' => 1], $resolver->resolve(['a' => 1], self::VALUES));
        $this->assertSame(['expr' => 1, 'b' => 2], $resolver->resolve(['expr' => 1, 'b' => 2], self::VALUES));
    }

    public function testAFailingTreeFailsTheStepWithItsPath()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('expr.nope: unknown_function:');

        (new ExpressionResolver())->resolve(self::BAD, self::VALUES);
    }

    public function testOnlyAnObjectHoldingExprIsATree()
    {
        $this->assertTrue(NodeKindCatalog::isExpression(self::SUM));
        $this->assertTrue(NodeKindCatalog::isExpression('{issue.id}'));
        $this->assertFalse(NodeKindCatalog::isExpression(['expr' => 1, 'b' => 2]));
        $this->assertFalse(NodeKindCatalog::isExpression(['a' => 1]));
        $this->assertFalse(NodeKindCatalog::isExpression(5));
    }

    /**
     * @dataProvider settings
     */
    public function testEverySettingAcceptsATreeAndRefusesABadOne($category, $kind, $config, $bad, $message)
    {
        $rules = $this->rules();

        $this->assertSame([], $rules->errors($category, $kind, $config), 'tree accepted');
        $errors = $rules->errors($category, $kind, $bad);
        $this->assertCount(1, $errors, 'bad tree refused');
        $this->assertStringStartsWith($message, $errors[0]);
    }

    public function testIdentifierSettingsRefuseATree()
    {
        $errors = $this->rules()->errors('action', 'connector_action', ['connection' => self::SUM, 'operation' => 'op']);

        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('config.connection must be a literal name', $errors[0]);
    }

    public static function settings()
    {
        return [
            'sub-process input' => ['flow', 'sub_process', ['workflowId' => 'w', 'inputs' => ['n' => self::SUM]],
                ['workflowId' => 'w', 'inputs' => ['n' => self::BAD]], 'config.inputs.n.nope: unknown_function: '],
            'called output' => ['trigger', 'called', ['outputs' => ['n' => self::SUM]],
                ['outputs' => ['n' => self::BAD]], 'config.outputs.n.nope: unknown_function: '],
            'loop items' => ['flow', 'loop_over', ['workflowId' => 'w', 'items' => ['expr' => ['field' => 'issue.subtasks']]],
                ['workflowId' => 'w', 'items' => self::BAD], 'config.items.nope: unknown_function: '],
            'wait until' => ['timer', 'wait_until', ['until' => self::SUM],
                ['until' => self::BAD], 'config.until.nope: unknown_function: '],
            'text setting' => ['actor', 'ask_user', ['userId' => ['expr' => ['field' => 'issue.assigneeId']], 'question' => self::SUM],
                ['userId' => 'u', 'question' => self::BAD], 'config.question.nope: unknown_function: '],
            'user setting' => ['actor', 'ask_user', ['userId' => ['expr' => ['field' => 'issue.assigneeId']], 'question' => 'q'],
                ['userId' => self::BAD, 'question' => 'q'], 'config.userId.nope: unknown_function: '],
        ];
    }

    private function rules()
    {
        return new class () extends NodeConfigRules {
            protected function exists($model, $id)
            {
                return true;
            }

            protected function timerMaxDays()
            {
                return 30;
            }

            protected function runtimeConfig()
            {
                return new RuntimeConfig();
            }
        };
    }
}
