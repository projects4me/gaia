<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\Acl;
use Gaia\Libraries\Security\ServiceAccess;
use Gaia\Libraries\Security\ServiceAcl;
use Gaia\Libraries\Security\TokenScope;
use PHPUnit\Framework\TestCase;

/**
 * A resource's permission map (`acl.permissions`, D-075) authorizes a mapped
 * action by the named permission instead of `{resource}.{action}`: the REST
 * action, related reads, included relationships, token scopes and its fields.
 * Unmapped actions keep their own permission; services ignore the map.
 *
 * The mapped resources here are Docpart (get => doc.get, create => doccontent.update) and Docassist, whose
 * create lists two permissions, any one of which allows it (create => [doccontent.update, docassist.create]).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclPermissionMapTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\Di::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
    }

    public function testMappedGetIsAllowedByTheMappedPermission()
    {
        $acl = $this->newAcl(['doc.get']);

        $this->assertTrue($acl->isModelActionAllowed('Docpart', 'get'));
        $this->assertTrue($acl->checkModelAccess('Docpart', 'get'));
    }

    public function testMappedGetIsDeniedWithoutTheMappedPermissionEvenWithItsOwn()
    {
        $acl = $this->newAcl(['docpart.get']);

        $this->assertFalse($acl->isModelActionAllowed('Docpart', 'get'));
        $this->expectException(\Gaia\Exception\Access::class);
        $this->expectExceptionMessage('Access Denied');
        $acl->checkModelAccess('Docpart', 'get');
    }

    public function testListAndDetailFollowTheMapThroughAuthorizeAction()
    {
        $this->newAcl(['doc.get'])->authorizeAction('docpart.get', 'user-1', 'Docpart');
        $this->addToAssertionCount(1);

        $this->expectException(\Gaia\Exception\Access::class);
        $this->newAcl(['docpart.get'])->authorizeAction('docpart.get', 'user-1', 'Docpart');
    }

    public function testMappedCreateFollowsTheMappedPermission()
    {
        $this->assertTrue($this->newAcl(['doccontent.update'])->isModelActionAllowed('Docpart', 'create'));
        $this->assertFalse($this->newAcl(['docpart.create', 'doc.get'])->isModelActionAllowed('Docpart', 'create'));
    }

    public function testUnmappedActionKeepsItsOwnPermission()
    {
        $this->assertTrue($this->newAcl(['docpart.update'])->isModelActionAllowed('Docpart', 'update'));
        $this->assertFalse($this->newAcl(['doc.update', 'doc.get'])->isModelActionAllowed('Docpart', 'update'));
    }

    public function testResourceWithoutAMapIsUnchanged()
    {
        $this->assertTrue($this->newAcl(['doc.get'])->isModelActionAllowed('Doc', 'get'));
        $this->assertFalse($this->newAcl(['docpart.get'])->isModelActionAllowed('Doc', 'get'));
    }

    public function testAuthorizationGroupsStillApplyToAMappedAction()
    {
        $acl = $this->newAcl(['doc.get'], null, ['Docpart' => ['Project']]);
        $this->assertFalse($acl->isModelActionAllowed('Docpart', 'get'));

        $acl = $this->newAcl(['doc.get', 'project.get'], null, ['Docpart' => ['Project']]);
        $this->assertTrue($acl->isModelActionAllowed('Docpart', 'get'));
    }

    public function testScopedTokenMustCoverTheMappedPermission()
    {
        $this->assertFalse($this->newAcl(['doc.get'], 'docpart.get')->isModelActionAllowed('Docpart', 'get'));
        $this->assertTrue($this->newAcl(['doc.get'], 'doc.get')->isModelActionAllowed('Docpart', 'get'));
    }

    public function testRelatedReadFollowsTheMap()
    {
        $this->newAcl(['doc.get'])->authorizeRelated('Doc', 'parts', 'get');
        $this->addToAssertionCount(1);

        $this->expectException(\Gaia\Exception\Access::class);
        $this->newAcl(['docpart.get'])->authorizeRelated('Comment', 'parts', 'get');
    }

    public function testIncludedRelationshipsFollowTheMap()
    {
        $this->assertSame(
            ['parts'],
            array_values($this->newAcl(['doc.get'])->filterAuthorizedRelationships('Doc', ['parts', 'comments'], 'get'))
        );
        $this->assertSame(
            ['comments'],
            array_values($this->newAcl(['docpart.get', 'comment.get'])
                ->filterAuthorizedRelationships('Doc', ['parts', 'comments'], 'get'))
        );
    }

    public function testFieldsOfAMappedActionAreOpenWhenTheActionIsAllowed()
    {
        $acl = $this->newAcl(['doc.get', 'doccontent.update']);

        $this->assertTrue($acl->isFieldActionAllowed('Docpart', 'body', 'get'));
        $this->assertTrue($acl->isFieldActionAllowed('Docpart', 'body', 'create'));
        $this->assertSame(['body' => 'x'], $acl->authorizeWritableFields('Docpart', ['body' => 'x'], 'create'));
        // update is unmapped: it needs docpart.update and the field permission
        $this->assertFalse($acl->isFieldActionAllowed('Docpart', 'body', 'update'));
    }

    public function testFieldsOfAMappedActionAreClosedWhenTheActionIsDenied()
    {
        $acl = $this->newAcl(['docpart.get', 'docpart.body.get']);

        $this->assertFalse($acl->isFieldActionAllowed('Docpart', 'body', 'get'));
    }

    public function testListedActionIsAllowedThroughTheFirstPermissionOnly()
    {
        $this->assertTrue($this->newAcl(['doccontent.update'])->isModelActionAllowed('Docassist', 'create'));
    }

    public function testListedActionIsAllowedThroughTheSecondPermissionOnly()
    {
        $this->assertTrue($this->newAcl(['docassist.create'])->isModelActionAllowed('Docassist', 'create'));
    }

    public function testListedActionIsAllowedThroughBothPermissions()
    {
        $this->assertTrue(
            $this->newAcl(['doccontent.update', 'docassist.create'])->isModelActionAllowed('Docassist', 'create')
        );
    }

    public function testListedActionIsDeniedWithNeitherPermission()
    {
        $acl = $this->newAcl(['doc.get', 'doccontent.get']);

        $this->assertFalse($acl->isModelActionAllowed('Docassist', 'create'));
        $this->expectException(\Gaia\Exception\Access::class);
        $acl->checkModelAccess('Docassist', 'create');
    }

    public function testScopedTokenMustCoverAListedPermissionTheActorHolds()
    {
        // The token covers only docassist.create, which the actor lacks; the actor's doccontent.update is not covered
        $this->assertFalse(
            $this->newAcl(['doccontent.update'], 'docassist.create')->isModelActionAllowed('Docassist', 'create')
        );
        $this->assertTrue(
            $this->newAcl(['doccontent.update'], 'doccontent.update')->isModelActionAllowed('Docassist', 'create')
        );
        $this->assertTrue(
            $this->newAcl(['docassist.create'], 'doccontent.update docassist.create')
                ->isModelActionAllowed('Docassist', 'create')
        );
    }

    public function testFieldsOfAListedActionAreOpenWhenTheActionIsAllowed()
    {
        $this->assertTrue($this->newAcl(['docassist.create'])->isFieldActionAllowed('Docassist', 'prompt', 'create'));
        $this->assertFalse($this->newAcl(['doc.get'])->isFieldActionAllowed('Docassist', 'prompt', 'create'));
    }

    public function testServicesIgnoreTheMapAndNeedTheResourcesOwnOptIn()
    {
        $access = new ServiceAccess(new class {
            public function getModelMeta($modelName)
            {
                $meta = [
                    'Docpart' => ['acl' => ['service' => ['actions' => ['get'], 'kinds' => ['runtime']]]],
                    'Doc' => ['acl' => []],
                ];

                return $meta[$modelName] ?? [];
            }
        });
        $newServiceAcl = function ($scope) use ($access) {
            $acl = new class(\Phalcon\Di\Di::getDefault(), 'runtime', $access) extends ServiceAcl {
                protected function getAuthorizationGroups($modelName)
                {
                    return [];
                }
            };

            return $acl->setTokenScope(new TokenScope($scope));
        };

        $this->assertTrue($newServiceAcl('docpart.get')->isModelActionAllowed('Docpart', 'get'));
        $this->assertFalse($newServiceAcl('doc.get')->isModelActionAllowed('Docpart', 'get'));
    }

    /**
     * An Acl whose actor holds exactly the given permissions (anything else is
     * denied), with Docpart mapped and an optional token scope.
     *
     * @param  string[]    $granted
     * @param  string|null $scope
     * @param  array       $groups Authorization groups per model.
     * @return Acl
     */
    private function newAcl(array $granted, $scope = null, array $groups = [])
    {
        $acl = new class(\Phalcon\Di\Di::getDefault(), Acl::RESOLUTION_RESTRICTIVE, $granted, $groups) extends Acl {
            private $granted;
            private $groups;

            public function __construct($di, $mode, array $granted, array $groups)
            {
                parent::__construct($di, $mode);
                $this->granted = $granted;
                $this->groups = $groups;
            }

            protected function loadPermissions($userId)
            {
            }

            protected function isResourceAllowed($resourceName)
            {
                return in_array($resourceName, $this->granted, true);
            }

            protected function getActionPermissions($modelName, $action)
            {
                $maps = [
                    'Docpart' => ['get' => ['doc.get'], 'create' => ['doccontent.update']],
                    'Docassist' => ['create' => ['doccontent.update', 'docassist.create']],
                ];

                return $maps[$modelName][$action] ?? null;
            }

            protected function getAuthorizationGroups($modelName)
            {
                return $this->groups[$modelName] ?? [];
            }

            protected function getRelatedModelName($modelAlias, $relName)
            {
                return ['parts' => 'Docpart', 'comments' => 'Comment'][$relName];
            }

            protected function isSystemField($modelName, $field, $action = 'get')
            {
                return false;
            }

            protected function isComputedField($modelName, $field)
            {
                return false;
            }

            protected function isStructuralField($modelName, $field)
            {
                return false;
            }

            protected function denyAccess($detail)
            {
                throw new \Gaia\Exception\Access('Access Denied');
            }
        };

        return $acl->setTokenScope(new TokenScope($scope));
    }
}
