<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Query;

use Gaia\Core\MVC\Models\Relationships\HasOneAndManyBase;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the join HasOneAndManyBase builds from a relationship's metadata condition:
 * a ?rels= join (no condition key) uses the condition as written, without PHP warnings or
 * deprecations; the related-records path renames the alias in it.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class HasOneAndManyJoinTest extends TestCase
{
    /**
     * @var array metadata of a hasMany relationship with a condition
     */
    private $meta = [
        'primaryKey' => 'id',
        'relatedModel' => '\\Gaia\\MVC\\Models\\Doclink',
        'relatedKey' => 'sourceDocId',
        'condition' => 'outgoingLinks.deleted = "0"',
    ];

    protected function setUp(): void
    {
        // Any warning or deprecation fails the test, as the CI diagnostics gate does.
        set_error_handler(function ($severity, $message, $file, $line) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testRelsJoinUsesTheConditionAsWritten()
    {
        $builder = $this->builder();

        $this->relationship()->prepareJoin('outgoingLinks', $this->meta, 'Doc', 'left', $builder, ["(outgoingLinks.projectId IN ('p1'))"]);

        $this->assertSame(
            [[
                '\\Gaia\\MVC\\Models\\Doclink',
                'Doc.id = outgoingLinks.sourceDocId AND outgoingLinks.deleted = "0" AND (outgoingLinks.projectId IN (\'p1\'))',
                'outgoingLinks',
                'left',
            ]],
            $builder->joins
        );
    }

    public function testRelatedRecordsJoinRenamesTheAliasInTheCondition()
    {
        $builder = $this->builder();
        $meta = $this->meta;
        $meta['condition'] = 'outgoingLinksDoclink.deleted = "0"';

        $this->relationship()->prepareJoin('Doclink', $meta, 'Doc', 'left', $builder, null, ['key' => 'Doclink', 'keyToReplace' => 'outgoingLinksDoclink']);

        $this->assertSame('Doc.id = Doclink.sourceDocId AND Doclink.deleted = "0"', $builder->joins[0][1]);
    }

    /**
     * prepareJoin uses no state of the relationship, so the DI-bound constructor is skipped.
     */
    private function relationship(): HasOneAndManyBase
    {
        return (new \ReflectionClass(HasOneAndManyBase::class))->newInstanceWithoutConstructor();
    }

    /**
     * A stand-in for the Phalcon query builder that records each join.
     */
    private function builder()
    {
        return new class {
            public $joins = [];

            public function join($model, $conditions, $alias, $type)
            {
                $this->joins[] = [$model, $conditions, $alias, $type];
            }
        };
    }
}
