<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Meta;

use Gaia\Libraries\Meta\PermissionMap;
use PHPUnit\Framework\TestCase;

/**
 * A permission map (`acl.permissions`, D-075) is validated when the metadata
 * is loaded: an unknown action or resource fails fast.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PermissionMapTest extends TestCase
{
    public function testMetadataWithoutAMapIsUnchanged()
    {
        $metadata = ['acl' => ['groups' => ['Project']], 'fields' => []];

        $this->assertSame($metadata, PermissionMap::apply('Docpart', $metadata));
        $this->assertSame([], PermissionMap::apply('Docpart', []));
    }

    public function testValidMapIsNormalizedAndResolved()
    {
        $metadata = PermissionMap::apply('Docpart', ['acl' => ['permissions' => [
            'get' => 'Doc.get',
            'create' => 'doccontent.update',
        ]]]);

        $this->assertSame(['get' => 'doc.get', 'create' => 'doccontent.update'], $metadata['acl']['permissions']);
        $this->assertSame(['doc.get'], PermissionMap::resolve($metadata, 'get'));
        $this->assertSame(['doccontent.update'], PermissionMap::resolve($metadata, 'create'));
        $this->assertNull(PermissionMap::resolve($metadata, 'update'));
        $this->assertNull(PermissionMap::resolve([], 'get'));
        $this->assertSame(['doc.get'], PermissionMap::resolve($metadata, 'GET'));
    }

    public function testListIsNormalizedKeptAListAndResolvedToAllItsPermissions()
    {
        $metadata = PermissionMap::apply('Docassist', ['acl' => ['permissions' => [
            'get' => 'doc.get',
            'create' => ['DocContent.update', ' docassist.create', 'doccontent.update'],
        ]]]);

        $this->assertSame(
            ['get' => 'doc.get', 'create' => ['doccontent.update', 'docassist.create']],
            $metadata['acl']['permissions']
        );
        $this->assertSame(['doccontent.update', 'docassist.create'], PermissionMap::resolve($metadata, 'create'));
        $this->assertSame(['doc.get'], PermissionMap::resolve($metadata, 'get'));
    }

    public function testMapOnAnAuthorizationGroupFailsAtLoad()
    {
        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage('Permission map of model Docpart is not allowed on an authorization group');

        PermissionMap::apply('Docpart', ['acl' => ['group' => true, 'permissions' => ['get' => 'doc.get']]]);
    }

    public function testInvalidMapFailsAtLoad()
    {
        foreach (self::invalidMaps() as $case => list($map, $problem)) {
            try {
                PermissionMap::apply('Docpart', ['acl' => ['permissions' => $map]]);
                $this->fail("{$case}: an invalid map was accepted");
            } catch (\Gaia\Exception\Exception $e) {
                $this->assertStringStartsWith('Permission map of model Docpart ', $e->getMessage(), $case);
                $this->assertStringContainsString($problem, $e->getMessage(), $case);
            }
        }
    }

    /**
     * @return array case => [map, expected problem]
     */
    public static function invalidMaps()
    {
        return [
            'not an array' => ['doc.get', 'must be a non-empty array'],
            'empty' => [[], 'must be a non-empty array'],
            'unknown action key' => [['list' => 'doc.get'], "maps unknown action 'list'"],
            'unknown mapped action' => [['get' => 'doc.read'], "maps 'get' to 'doc.read', which is not"],
            'no action' => [['get' => 'doc'], "maps 'get' to 'doc', which is not"],
            'field permission' => [['get' => 'doc.title.get'], "maps 'get' to 'doc.title.get', which is not"],
            'not a string' => [['get' => 42], "maps 'get' to 'integer', which is not"],
            'empty list' => [['create' => []], "maps 'create' to an empty or keyed list"],
            'keyed list' => [['create' => ['a' => 'doc.get']], "maps 'create' to an empty or keyed list"],
            'list with a bad entry' => [['create' => ['doc.get', 'doc.read']], "maps 'create' to 'doc.read', which is not"],
            'list with an unknown resource' => [['create' => ['doc.get', 'nosuchmodel.create']],
                "whose resource 'nosuchmodel' is unknown"],
            'nested list' => [['create' => [['doc.get']]], "maps 'create' to 'array', which is not"],
            'unknown resource' => [['get' => 'nosuchmodel.get'], "whose resource 'nosuchmodel' is unknown"],
            'path in resource' => [['get' => 'do/c.get'], "whose resource 'do/c' is unknown"],
        ];
    }
}
