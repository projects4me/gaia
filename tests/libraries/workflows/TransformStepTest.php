<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\ErrorPorts;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\NodeConfigRules;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\SideEffectClass;
use Gaia\Libraries\Workflows\TransformContext;
use Gaia\Libraries\Workflows\TransformStep;
use Gaia\Libraries\Workflows\WorkflowStepException;
use PHPUnit\Framework\TestCase;

/**
 * The transform step (Workflows D-019): its `outputs` are checked on save, evaluated against the run, merged into the
 * run's vars (run-wide, later writes win) and returned as the step's outputs; later steps read them as `vars`, by
 * tree or braces; a failing expression fails the step non_retryable with its path and merges nothing.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformStepTest extends TestCase
{
    private const RELEASE = ['expr' => ['concat' => ['Release ', ['field' => 'issue.number']]]];
    private const NUMBER = ['expr' => ['field' => 'issue.number']];
    private const BAD = ['expr' => ['nope' => [1]]];

    public function testTheKindIsAPureActionGoingOnByNext()
    {
        $catalog = new NodeKindCatalog();

        $this->assertTrue($catalog->has('action', 'transform'));
        $this->assertSame(SideEffectClass::PURE, $catalog->sideEffectOf('transform'));
        $this->assertSame(['next'], $catalog->ports('action', 'transform', ['outputs' => ['a' => self::NUMBER]]));
        $this->assertSame(
            ['type' => 'transformOutputs', 'required' => true],
            $catalog->configFields('action', 'transform')['outputs']
        );
        $this->assertSame([], $catalog->compensatePorts('action', 'transform'), 'nothing to undo');
        $this->assertNotSame([], $catalog->errorPorts('action', 'transform'));
    }

    public function testValidOutputsAreAccepted()
    {
        $this->assertSame([], $this->rules()->errors('action', 'transform', [
            'outputs' => ['releaseName' => self::RELEASE, 'n_2' => self::NUMBER, '_x' => ['expr' => 1]],
        ]));
    }

    /**
     * @dataProvider badOutputs
     */
    public function testBadOutputsAreRefusedOnSave($outputs, $message)
    {
        $errors = $this->rules()->errors('action', 'transform', ['outputs' => $outputs]);

        $this->assertCount(1, $errors);
        $this->assertStringStartsWith($message, $errors[0]);
    }

    public static function badOutputs()
    {
        return [
            'missing' => [null, 'config.outputs is required for transform.'],
            'a list' => [[self::NUMBER], 'config.outputs must be an object'],
            'a string' => ['{issue.number}', 'config.outputs must be an object'],
            'a bad name' => [['release-name' => self::NUMBER], 'config.outputs.release-name must be named with letters'],
            'a leading digit' => [['2x' => self::NUMBER], 'config.outputs.2x must be named with letters'],
            'not a tree' => [['a' => '{issue.number}'], 'config.outputs.a must be a transform expression'],
            'a bad tree' => [['a' => self::BAD], 'config.outputs.a.nope: unknown_function: '],
        ];
    }

    public function testTheStepMergesItsOutputsIntoTheRunsVarsAndReturnsThem()
    {
        $context = $this->context();
        $context->vars = ['kept' => true, 'n' => 1];

        $outputs = (new TransformStep())->run(
            ['outputs' => ['releaseName' => self::RELEASE, 'n' => self::NUMBER]],
            $context
        );

        $this->assertSame(['releaseName' => 'Release 42', 'n' => 42], $outputs);
        $this->assertSame(['releaseName' => 'Release 42', 'n' => 42, 'kept' => true], $context->vars);
    }

    public function testOutputsReadTheVarsAsTheStepFoundThem()
    {
        $context = $this->context();
        $context->vars = ['n' => 1];

        $outputs = (new TransformStep())->run(['outputs' => [
            'n' => self::NUMBER,
            'before' => ['expr' => ['field' => 'vars.n']],
        ]], $context);

        $this->assertSame(['n' => 42, 'before' => 1], $outputs);
    }

    public function testALaterStepReadsTheVarsByTreeOrBraces()
    {
        $context = $this->context();
        (new TransformStep())->run(['outputs' => ['releaseName' => self::RELEASE]], $context);
        $resolver = new ExpressionResolver();
        $transform = TransformContext::forRun($context);

        $this->assertSame('Release 42', $resolver->resolve('{vars.releaseName}', $context->values(), $transform));
        $this->assertSame('Ship Release 42', $resolver->resolve('Ship {vars.releaseName}', $context->values(), $transform));
        $this->assertSame(
            'RELEASE 42',
            $resolver->resolve(['expr' => ['upper' => [['field' => 'vars.releaseName']]]], $context->values(), $transform)
        );
    }

    public function testAFailingExpressionFailsTheStepWithItsPathAndMergesNothing()
    {
        $context = $this->context();
        $context->vars = ['kept' => true];

        try {
            (new TransformStep())->run(['outputs' => ['good' => self::NUMBER, 'bad' => self::BAD]], $context);
            $this->fail('A failing expression must fail the step');
        } catch (WorkflowStepException $e) {
            $this->assertStringStartsWith('outputs.bad.expr.nope: unknown_function:', $e->getMessage());
            $this->assertSame(ErrorPorts::NON_RETRYABLE, ErrorPorts::classOf($e));
        }
        $this->assertSame(['kept' => true], $context->vars);
    }

    public function testAValueTheRunCannotStoreAsJsonFailsTheStepAndMergesNothing()
    {
        $context = new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Flow', 'version' => 1], 'u', [
            'issue' => ['title' => "bad \xff byte"],
        ]);

        try {
            (new TransformStep())->run(['outputs' => ['title' => ['expr' => ['field' => 'issue.title']]]], $context);
            $this->fail('A value that is not valid UTF-8 must fail the step');
        } catch (WorkflowStepException $e) {
            $this->assertStringStartsWith('outputs.title.expr.field: type_mismatch:', $e->getMessage());
            $this->assertSame(ErrorPorts::NON_RETRYABLE, ErrorPorts::classOf($e));
        }
        $this->assertSame([], $context->vars);
    }

    public function testAStoredRunReadsItsVarsBack()
    {
        $run = ['id' => 'run-1', 'workflowId' => 'wf-1', 'workflowVersion' => 1, 'vars' => '{"releaseName":"Release 42"}'];

        $context = RunContext::forRun($run, null, ['vars' => 'shadowed']);

        $this->assertSame(['releaseName' => 'Release 42'], $context->vars);
        $this->assertSame(['releaseName' => 'Release 42'], $context->values()['vars']);
        $this->assertSame([], RunContext::forRun(['vars' => null] + $run, null, [])->vars);
    }

    /**
     * @return RunContext
     */
    private function context()
    {
        return new RunContext('run-1', ['id' => 'wf-1', 'name' => 'Flow', 'version' => 1], 'u', [
            'issue' => ['number' => 42],
        ]);
    }

    /**
     * @return NodeConfigRules
     */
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
