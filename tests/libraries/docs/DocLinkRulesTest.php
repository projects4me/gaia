<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocLinkRules;
use Gaia\Libraries\Docs\DocLinks;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DocLinkRules over fake doc and link data (Docs D-018). The
 * 422s and the read scoping on the API are covered by the api-tester cases.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocLinkRulesTest extends TestCase
{
    /**
     * @var array doc id => project id
     */
    private $projects = [
        'a' => 'p1',
        'b' => 'p1',
        'c' => 'p2',
    ];

    /**
     * @var array[] existing links as [source, target, type]
     */
    private $existing = [
        ['a', 'b', DocLinkRules::REFERENCES],
    ];

    public function testLinkInOneProjectPasses()
    {
        $result = $this->rules()->check('a', 'b', DocLinkRules::RELATES);

        $this->assertNull($result['error']);
        $this->assertSame('p1', $result['projectId']);
        $this->assertSame('p1', $result['targetProjectId']);
    }

    public function testLinkAcrossProjectsPassesWithBothProjects()
    {
        $result = $this->rules()->check('a', 'c', DocLinkRules::REFERENCES);

        $this->assertNull($result['error']);
        $this->assertSame('p1', $result['projectId']);
        $this->assertSame('p2', $result['targetProjectId']);
    }

    public function testUnknownTypeIsRefused()
    {
        $result = $this->rules()->check('a', 'c', 'blocks');

        $this->assertSame(DocLinkRules::UNKNOWN_TYPE, $result['error']);
        $this->assertSame('type', $result['field']);
    }

    public function testSelfLinkIsRefused()
    {
        $this->assertSame(DocLinkRules::SELF_LINK, $this->rules()->check('a', 'a', DocLinkRules::RELATES)['error']);
    }

    public function testMissingDocIsRefused()
    {
        $target = $this->rules()->check('a', 'gone', DocLinkRules::RELATES);
        $source = $this->rules()->check('gone', 'a', DocLinkRules::RELATES);

        $this->assertSame(DocLinkRules::DOC_MISSING, $target['error']);
        $this->assertSame('targetDocId', $target['field']);
        $this->assertSame(DocLinkRules::DOC_MISSING, $source['error']);
        $this->assertSame('sourceDocId', $source['field']);
    }

    public function testDuplicateIsRefused()
    {
        $this->assertSame(DocLinkRules::DUPLICATE, $this->rules()->check('a', 'b', DocLinkRules::REFERENCES)['error']);
    }

    public function testSameDocsWithAnotherTypeOrDirectionPass()
    {
        $this->assertNull($this->rules()->check('a', 'b', DocLinkRules::RELATES)['error']);
        $this->assertNull($this->rules()->check('b', 'a', DocLinkRules::REFERENCES)['error']);
    }

    /**
     * @return DocLinkRules
     */
    private function rules()
    {
        $links = $this->createMock(DocLinks::class);
        $links->method('projectOf')->willReturnCallback(function ($docId) {
            return $this->projects[$docId] ?? null;
        });
        $links->method('exists')->willReturnCallback(function ($source, $target, $type) {
            return in_array([$source, $target, $type], $this->existing, true);
        });

        return new DocLinkRules($links);
    }
}
