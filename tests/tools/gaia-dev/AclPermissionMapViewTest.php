<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\GaiaDev;

use GaiaDev\Docs\AclMatrixPage;
use GaiaDev\Query\AclQuery;
use GaiaDev\Query\GraphReader;
use PHPUnit\Framework\TestCase;

/**
 * gaia-dev shows a resource's permission map (RBAC D-075): `acl <resource>`
 * prints it, and the ACL matrix reads a mapped action from the mapped permission.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Tools\GaiaDev
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclPermissionMapViewTest extends TestCase
{
    public function testAclQueryShowsThePermissionMap(): void
    {
        $answer = (new AclQuery())->run($this->graph(), ['docpart'], []);

        $this->assertSame(
            'get by doc.get create by doccontent.update (RBAC D-075; other actions need their own permission)',
            $answer['permission map']
        );
    }

    public function testAclQueryShowsAListedPermissionAsAlternatives(): void
    {
        $answer = (new AclQuery())->run($this->graph(), ['docassist'], []);

        $this->assertSame(
            'create by doccontent.update or docassist.create (RBAC D-075; other actions need their own permission)',
            $answer['permission map']
        );
    }

    public function testAclQueryOmitsTheMapWhenThereIsNone(): void
    {
        $this->assertArrayNotHasKey('permission map', (new AclQuery())->run($this->graph(), ['doc'], []));
    }

    public function testMatrixReadsMappedActionsFromTheMappedPermission(): void
    {
        $page = (new AclMatrixPage())->build($this->graph())['acl-matrix.md'];

        // docpart: get from doc.get, create from doccontent.update (not granted), update and delete its own
        $this->assertMatchesRegularExpression('/\|\s*docpart\s*\|\s*g-u-\s*\|/', $page);
        $this->assertMatchesRegularExpression('/\|\s*doc\s*\|\s*g---\s*\|/', $page);
        // docassist: create from either doccontent.update (not granted) or docassist.create (granted)
        $this->assertMatchesRegularExpression('/\|\s*docassist\s*\|\s*-c--\s*\|/', $page);
    }

    /**
     * Two resources, docpart mapped (get => doc.get, create => doccontent.update),
     * docassist mapped (create => [doccontent.update, docassist.create]),
     * and one profile granted doc.get, docpart.update and docassist.create.
     *
     * @return GraphReader
     */
    private function graph(): GraphReader
    {
        $nodes = [
            ['controller:doc', []],
            ['controller:docpart', []],
            ['controller:docassist', []],
            ['model:Doc', ['acl' => ['groups' => ['Project']]]],
            ['model:Docpart', ['acl' => ['permissions' => ['get' => 'doc.get', 'create' => 'doccontent.update']]]],
            ['model:Docassist', ['acl' => ['permissions' => [
                'create' => ['doccontent.update', 'docassist.create'],
            ]]]],
            ['profile:editor', []],
        ];
        foreach (['doc.get', 'docpart.get', 'docpart.update', 'docassist.create'] as $permission) {
            $nodes[] = ['permission:' . $permission, ['kind' => 'action']];
        }
        $edges = [
            ['controller:doc', 'serves', 'model:Doc'],
            ['controller:docpart', 'serves', 'model:Docpart'],
            ['controller:docassist', 'serves', 'model:Docassist'],
            ['profile:editor', 'grants', 'permission:docassist.create'],
            ['profile:editor', 'grants', 'permission:doc.get'],
            ['profile:editor', 'grants', 'permission:docpart.update'],
        ];

        $document = ['nodes' => [], 'edges' => []];
        foreach ($nodes as list($id, $attributes)) {
            list($type, $key) = explode(':', $id, 2);
            $document['nodes'][] = ['id' => $id, 'type' => $type, 'key' => $key, 'attributes' => $attributes];
        }
        foreach ($edges as list($from, $type, $to)) {
            $document['edges'][] = ['from' => $from, 'type' => $type, 'to' => $to];
        }

        return new GraphReader($document);
    }
}
