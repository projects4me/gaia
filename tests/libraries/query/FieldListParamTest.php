<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Query;

use Gaia\Core\MVC\Models\Query\FieldListParam;
use Gaia\Exception\BadRequest;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for FieldListParam: sort, group, order and fields columns accept plain field names only, and any
 * expression is a 400 (agaia-4669).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListParamTest extends TestCase
{
    public function testSortNamesEachFieldWithoutSignOrDirection()
    {
        $this->assertSame(
            ['Issue.name', 'subject', 'project.name'],
            FieldListParam::sortFields('Issue.name DESC, -subject ,+project.name asc')
        );
    }

    public function testAnEmptySortNamesNoField()
    {
        $this->assertSame([], FieldListParam::sortFields(''));
        $this->assertSame([], FieldListParam::sortFields(null));
        $this->assertSame([], FieldListParam::sortFields('0'));
    }

    /**
     * @dataProvider sortExpressions
     */
    public function testASortExpressionIsABadRequest($sort, $shown)
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid sort: "' . $shown . '" is not a field name');

        FieldListParam::sortFields($sort);
    }

    public static function sortExpressions()
    {
        return [
            'parenthesised field' => ['(Issue.name)', '(Issue.name)'],
            'function' => ['LENGTH(Issue.name)', 'LENGTH(Issue.name)'],
            'second part' => ['Issue.name, LENGTH(Issue.name) DESC', 'LENGTH(Issue.name) DESC'],
            'function with a comma' => ['COALESCE(Issue.name, Issue.subject)', 'COALESCE(Issue.name'],
            'arithmetic' => ['Issue.issueNumber * 1', 'Issue.issueNumber * 1'],
            'three parts' => ['a.b.c', 'a.b.c'],
            'nested list' => [[['Issue.name']], 'array'],
        ];
    }

    public function testGroupNamesEachField()
    {
        $this->assertSame(['Issue.id', 'statusId'], FieldListParam::groupFields(['Issue.id', 'statusId']));
        $this->assertSame(['Issue.id', 'statusId'], FieldListParam::groupFields('Issue.id, statusId'));
    }

    /**
     * @dataProvider groupExpressions
     */
    public function testAGroupExpressionIsABadRequest($group)
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid group: "');

        FieldListParam::groupFields($group);
    }

    public static function groupExpressions()
    {
        return [
            'function' => ['LENGTH(Issue.name)'],
            'parenthesised field' => [['(Issue.name)']],
            'direction' => ['Issue.name DESC'],
        ];
    }

    public function testOrderIsAscOrDescInAnyCase()
    {
        FieldListParam::assertOrder('asc');
        FieldListParam::assertOrder('DESC');
        FieldListParam::assertOrder('');
        FieldListParam::assertOrder(null);

        $this->addToAssertionCount(1);
    }

    public function testAnyOtherOrderIsABadRequest()
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid order: ", LENGTH(Issue.name)" is not ASC or DESC.');

        FieldListParam::assertOrder(', LENGTH(Issue.name)');
    }

    public function testASelectColumnIsSplitIntoAliasAndField()
    {
        $this->assertSame(['alias' => 'Issue', 'field' => 'name'], FieldListParam::selectColumn('Issue.name'));
        $this->assertSame(
            ['alias' => 'project', 'field' => 'name'],
            FieldListParam::selectColumn(' project.name as project_name ')
        );
        $this->assertSame(['alias' => null, 'field' => 'name'], FieldListParam::selectColumn('name'));
        $this->assertSame(['alias' => 'members', 'field' => '*'], FieldListParam::selectColumn('members.*'));
        $this->assertSame(
            ['alias' => 'Issue', 'field' => 'lastActivityDate'],
            FieldListParam::selectColumn('Issue.lastActivityDate')
        );
    }

    /**
     * @dataProvider selectExpressions
     */
    public function testASelectExpressionIsABadRequest($column)
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid fields: "');

        FieldListParam::selectColumn($column);
    }

    public static function selectExpressions()
    {
        return [
            'function with alias' => ['LENGTH(Issue.name) AS x'],
            'function' => ['MAX(Issue.name)'],
            'bare star' => ['*'],
            'expression alias' => ['Issue.name AS LENGTH(x)'],
            'arithmetic' => ['Issue.issueNumber + 1'],
            'not a string' => [['Issue.name']],
            'star with an alias' => ['Issue.* AS x'],
        ];
    }
}
