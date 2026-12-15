<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\Decimal;
use Gaia\Libraries\Transform\Evaluator;
use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Transform\TransformError;
use Gaia\Libraries\Transform\TransformLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests validating and evaluating expressions that call functions, with the
 * sample group standing in for the real ones (Transform D-002 to D-006).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EvaluatorTest extends TestCase
{
    /**
     * @return array[] expression, context, expected result
     */
    public static function results(): array
    {
        return [
            'variadic call' => [['join' => ['v', ['field' => 'm.name'], '!']], ['m' => ['name' => '4']], 'v4!'],
            'nested calls' => [['join' => [['join' => ['a', 'b']], 'c']], [], 'abc'],
            'null propagates' => [['join' => ['v', ['field' => 'm.missing']]], [], null],
            'null handled' => [['isNull' => [['field' => 'm.missing']]], [], true],
            'lazy branch not evaluated' => [['pick' => [true, 'yes', ['fail' => []]]], [], 'yes'],
            'lazy other branch' => [['pick' => [false, ['fail' => []], 'no']], [], 'no'],
            'bindings per item' => [
                ['each' => [['field' => 'issue.tags'], ['join' => ['#', ['field' => 'item']]]]],
                ['issue' => ['tags' => ['a', 'b']]],
                ['#a', '#b'],
            ],
            'bindings do not leak' => [
                ['each' => [['field' => 'issue.tags'], ['field' => 'issue.name']]],
                ['issue' => ['tags' => ['a'], 'name' => 'n']],
                ['n'],
            ],
            'now from the context' => [['clock' => []], ['now' => '2026-12-15T10:00:00Z'], '2026-12-15T10:00:00Z'],
            'no now in the context' => [['clock' => []], [], null],
            'empty list passes as an object' => [['keys' => [[]]], [], []],
            'context float' => [['field' => 'a'], ['a' => 1.25], Decimal::of('1.25')],
            'context whole float' => [['field' => 'a'], ['a' => 3.0], 3],
            'context small float' => [['field' => 'a'], ['a' => 1.0e-7], Decimal::of('0.0000001')],
            'context large float' => [['field' => 'a'], ['a' => 1.5e25], Decimal::of('15000000000000000000000000')],
            'context float shortest form' => [['field' => 'a'], ['a' => 0.1], Decimal::of('0.1')],
            'list index without leading zeros' => [['field' => 'l.1'], ['l' => ['a', 'b']], 'b'],
            'list index with a leading zero is missing' => [['field' => 'l.01'], ['l' => ['a', 'b']], null],
        ];
    }

    /**
     * @param mixed $expression
     * @param array $context
     * @param mixed $expected
     * @return void
     */
    #[DataProvider('results')]
    public function testEvaluates($expression, array $context, $expected): void
    {
        $this->assertEquals($expected, $this->evaluator()->evaluate($expression, $context, 1));
    }

    /**
     * @return array[] expression, context, limits, expected code, expected path
     */
    public static function errors(): array
    {
        return [
            'too few arguments' => [['repeat' => ['a']], [], [], 'arity_mismatch', 'repeat'],
            'too many arguments' => [['isNull' => [1, 2]], [], [], 'arity_mismatch', 'isNull'],
            'variadic needs its minimum' => [['join' => []], [], [], 'arity_mismatch', 'join'],
            'arguments must be a list' => [['join' => 'a'], [], [], 'invalid_expression', 'join'],
            'literal of the wrong type' => [['repeat' => ['a', 'b']], [], [], 'type_mismatch', 'repeat[1]'],
            'return type of the wrong type' => [['repeat' => ['a', ['isNull' => [1]]]], [], [], 'type_mismatch', 'repeat[1].isNull'],
            'decimal is not an integer' => [['repeat' => ['a', ['decimal' => '2']]], [], [], 'type_mismatch', 'repeat[1].decimal'],
            'list is not a string' => [['join' => ['a', [1]]], [], [], 'type_mismatch', 'join[1]'],
            'field of the wrong type' => [['join' => ['v', ['field' => 'm.n']]], ['m' => ['n' => 4]], [], 'type_mismatch', 'join[1].field'],
            'deep field of the wrong type' => [
                ['pick' => [true, ['join' => ['a', ['field' => 'x']]], 'b']],
                ['x' => true],
                [],
                'type_mismatch',
                'pick[1].join[1].field',
            ],
            'function error at the call' => [['join' => ['a', ['fail' => []]]], [], [], 'division_by_zero', 'join[1].fail'],
            'function error at an argument' => [['repeat' => ['a', -1]], [], [], 'negative_count', 'repeat[1]'],
            'steps charged by a function' => [['repeat' => ['a', 20]], [], ['maxSteps' => 10], 'limit_exceeded', 'repeat'],
            'steps counted per item' => [
                ['each' => [['field' => 'l'], ['field' => 'item']]],
                ['l' => [1, 2, 3, 4]],
                ['maxSteps' => 5],
                'limit_exceeded',
                'each[1].field',
            ],
            'function list over the cap' => [['range' => [3]], [], ['maxListLength' => 2], 'limit_exceeded', 'range'],
            'function string over the size limit' => [
                ['join' => ['v', ['repeat' => ['a', 20]]]],
                [],
                ['maxOutputBytes' => 10],
                'limit_exceeded',
                'join[1].repeat',
            ],
            'result over the size limit' => [['range' => [10]], [], ['maxOutputBytes' => 10], 'limit_exceeded', ''],
            'nodes limit counts calls' => [['join' => ['a', 'b']], [], ['maxNodes' => 2], 'limit_exceeded', 'join[1]'],
            'function result outside the language' => [['half' => [3]], [], [], 'type_mismatch', 'half'],
            'PHP arithmetic error in a function' => [['quotient' => [1, 0]], [], [], 'type_mismatch', 'quotient'],
            'nested function list over the cap' => [['nest' => [3]], [], ['maxListLength' => 2], 'limit_exceeded', 'nest'],
            'context float that is not finite' => [['field' => 'a'], ['a' => INF], [], 'type_mismatch', 'field'],
            'context string not UTF-8' => [['field' => 'a'], ['a' => "\xC3\x28"], [], 'type_mismatch', 'field'],
            'literal string not UTF-8' => [['join' => ["\xC3\x28"]], [], [], 'invalid_expression', 'join[0]'],
            'field name with whitespace' => [['field' => 'a '], [], [], 'invalid_expression', 'field'],
            'unknown version' => [['join' => ['a']], [], [], 'unknown_catalog_version', ''],
        ];
    }

    /**
     * @param mixed  $expression
     * @param array  $context
     * @param array  $limits
     * @param string $code
     * @param string $path
     * @return void
     */
    #[DataProvider('errors')]
    public function testRefuses($expression, array $context, array $limits, string $code, string $path): void
    {
        $version = $code === 'unknown_catalog_version' ? 2 : 1;
        try {
            $this->evaluator($limits)->evaluate($expression, $context, $version);
            $this->fail('Expected a TransformError');
        } catch (TransformError $error) {
            $this->assertSame(['code' => $code, 'path' => $path], $error->toArray(), $error->getMessage());
        }
    }

    /**
     * @return void
     */
    public function testRefusesTwoFunctionsWithOneName(): void
    {
        $this->expectException(\LogicException::class);
        new TransformCatalog([new SampleFunctions(), new SampleFunctions()]);
    }

    /**
     * @return void
     */
    public function testDescribesTheCatalogByGroup(): void
    {
        $described = (new TransformCatalog([new SampleFunctions()]))->describe();

        $this->assertSame(['sample'], array_keys($described));
        $this->assertSame([
            'name' => 'join',
            'params' => ['string'],
            'variadic' => true,
            'minArgs' => 1,
            'returns' => 'string',
            'nullBehaviour' => 'propagate',
            'lazy' => false,
            'weight' => 1,
        ], $described['sample']['functions'][0]);
    }

    /**
     * @param array $limits
     * @return Evaluator
     */
    private function evaluator(array $limits = []): Evaluator
    {
        return new Evaluator(new TransformCatalog([new SampleFunctions()]), new TransformLimits($limits));
    }
}
