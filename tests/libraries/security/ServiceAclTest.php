<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Exception\UnAuthorized;
use Gaia\Libraries\Security\ServiceAccess;
use Gaia\Libraries\Security\ServiceAcl;
use Gaia\Libraries\Security\TokenScope;
use PHPUnit\Framework\TestCase;

/**
 * A service token's Acl is deny by default (D-066): a resource is reachable
 * only when it opted in for the action and kind and the token's scope covers
 * it; no role or permission row is consulted, and every denial is a 401.
 *
 * `Widget` opts in for runtime reads and updates with a record filter,
 * `Gizmo` for runtime reads grouped under `Widget`, `Gear` for updates
 * without a filter, `Rotor` for updates of the calling client's own record
 * through a dedicated scope (D-068), `Sprocket` for hermes creates of its
 * `name` (D-076), and `Gadget` does not opt in.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceAclTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\Di::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
    }

    public function testOptedInResourceCoveredByScopeIsAllowed()
    {
        $acl = $this->newAcl('widget.get');

        $acl->authorizeAction('widget.get', null, 'Widget');
        $this->assertTrue($acl->checkAccess('widget.get'));
    }

    public function testResourceNotOptedInIsDeniedWith401EvenUnderFullScope()
    {
        $this->expectException(UnAuthorized::class);
        $this->newAcl('*.*')->authorizeAction('gadget.get', null, 'Gadget');
    }

    public function testOptedInResourceOutsideTheScopeIsDenied()
    {
        $this->expectException(UnAuthorized::class);
        $this->newAcl('gadget.get')->authorizeAction('widget.get', null, 'Widget');
    }

    public function testTokenWithoutPermissionScopesReachesNothing()
    {
        foreach ([null, '', 'application'] as $scope) {
            $this->assertFalse($this->newAcl($scope)->isModelActionAllowed('Widget', 'get'), (string) $scope);
        }
    }

    public function testOtherKindIsDenied()
    {
        $this->assertFalse($this->newAcl('widget.get', 'hermes')->isModelActionAllowed('Widget', 'get'));
    }

    public function testUpdateNeedsARecordFilter()
    {
        $acl = $this->newAcl('widget.* gear.*');

        $this->assertTrue($acl->isModelActionAllowed('Widget', 'update'));
        $this->assertFalse($acl->isModelActionAllowed('Gear', 'update'));
    }

    public function testCreateNeedsTheOptInTheScopeAndTheKind()
    {
        $this->assertTrue($this->newAcl('sprocket.create', 'hermes')->isModelActionAllowed('Sprocket', 'create'));
        $this->assertTrue($this->newAcl('sprocket.*', 'hermes')->isModelActionAllowed('Sprocket', 'create'));

        $this->assertFalse($this->newAcl('gear.*', 'hermes')->isModelActionAllowed('Gear', 'create'), 'no opt-in');
        $this->assertFalse($this->newAcl('sprocket.get', 'hermes')->isModelActionAllowed('Sprocket', 'create'), 'no scope');
        $this->assertFalse($this->newAcl('sprocket.create')->isModelActionAllowed('Sprocket', 'create'), 'other kind');
        $this->assertFalse($this->newAcl('sprocket.*', 'hermes')->isModelActionAllowed('Sprocket', 'delete'), 'delete');

        $this->expectException(UnAuthorized::class);
        $this->newAcl('gear.*')->checkModelAccess('Gear', 'create');
    }

    public function testACreateWritesOnlyTheListedFields()
    {
        $written = $this->newAcl('sprocket.create', 'hermes')->authorizeWritableFields(
            'Sprocket',
            ['name' => 'nightly', 'slot' => '2026-12-03T00:00', 'serviceClientId' => 'forged'],
            'create'
        );

        $this->assertSame(['name' => 'nightly'], $written);
    }

    public function testACreateDropsUnlistedLinkageIdsAndNestedPayloads()
    {
        $written = $this->newAcl('sprocket.create', 'hermes')->authorizeWritableFields(
            'Sprocket',
            ['id' => 'chosen', 'name' => 'nightly', 'projectId' => 'other', 'children' => [['name' => 'x']]],
            'create'
        );

        $this->assertSame(['name' => 'nightly'], $written);
    }

    public function testACreateIsInScopeOnlyWhereCreateIsOpen()
    {
        $this->newAcl('sprocket.create', 'hermes')->assertCreateInScope('Sprocket', ['name' => 'nightly']);
        $this->addToAssertionCount(1);

        $this->expectException(UnAuthorized::class);
        $this->newAcl('sprocket.create')->assertCreateInScope('Sprocket', ['name' => 'nightly']);
    }

    public function testAnUpdateWithoutARecordStaysDeniedWhereCreateIsOpen()
    {
        $this->expectException(UnAuthorized::class);
        $this->newAcl('sprocket.*', 'hermes')->assertWriteInScope('Sprocket', ['name' => 'nightly'], null);
    }

    public function testACreateRecordsTheCallingClientOnlyWhereTheModelDeclaresTheField()
    {
        $acl = $this->newAcl('cog.create sprocket.create', 'hermes');

        $this->assertSame(
            ['name' => 'nightly', 'serviceClientId' => 'svc-self'],
            $acl->stampCreate('Cog', ['name' => 'nightly', 'serviceClientId' => 'forged'])
        );
        $this->assertSame(['name' => 'nightly'], $acl->stampCreate('Sprocket', ['name' => 'nightly']));
    }

    public function testDedicatedScopeAloneGrantsTheAction()
    {
        $this->assertTrue($this->newAcl('rotor.rotate')->isModelActionAllowed('Rotor', 'update'));

        foreach (['rotor.update', 'rotor.*', '*.*', 'rotor.rotate.extra'] as $scope) {
            $this->assertFalse($this->newAcl($scope)->isModelActionAllowed('Rotor', 'update'), $scope);
        }
        $this->assertFalse($this->newAcl('rotor.rotate', 'hermes')->isModelActionAllowed('Rotor', 'update'));
    }

    public function testOnlyListedFieldsAreWritten()
    {
        $written = $this->newAcl('rotor.rotate')->authorizeWritableFields(
            'Rotor',
            ['id' => 'own-rotor', 'rotateSecret' => true, 'status' => 'disabled', 'name' => 'x'],
            'update'
        );

        $this->assertSame(['id' => 'own-rotor', 'rotateSecret' => true], $written);
    }

    public function testFilterBindsTheCallingClient()
    {
        $params = [];
        $this->newAcl('rotor.rotate')->applyRecordScope('Rotor', $params);

        $this->assertSame('(Rotor.clientId = :serviceClientId:)', $params['aclWhere']);
        $this->assertSame(['serviceClientId' => 'svc-self'], $params['aclBind']);

        $params = [];
        $this->newAcl('widget.get')->applyRecordScope('Widget', $params);
        $this->assertSame([], $params['aclBind']);
    }

    public function testAWriteMustTargetARecordInsideTheFilter()
    {
        $acl = $this->newAcl('rotor.rotate');
        $acl->assertWriteInScope('Rotor', ['rotateSecret' => true], 'own-rotor');

        $this->expectException(UnAuthorized::class);
        $acl->assertWriteInScope('Rotor', ['rotateSecret' => true], 'other-rotor');
    }

    public function testAWriteWithoutARecordIsDenied()
    {
        $this->expectException(UnAuthorized::class);
        $this->newAcl('rotor.rotate')->assertWriteInScope('Rotor', ['rotateSecret' => true]);
    }

    public function testAuthorizationGroupMustBeOpenToTheService()
    {
        $this->assertTrue($this->newAcl('gizmo.get widget.get')->isModelActionAllowed('Gizmo', 'get'));
        $this->assertFalse($this->newAcl('gizmo.get', 'runtime', ['Gizmo' => ['Gadget']])
            ->isModelActionAllowed('Gizmo', 'get'));
    }

    public function testIncludedRelationshipsNotOpenToTheServiceAreOmitted()
    {
        $acl = $this->newAcl('widget.get gadget.get gizmo.get');

        $this->assertSame(['gizmos'], array_values($acl->filterAuthorizedRelationships('Widget', ['gizmos', 'gadgets'], 'get')));
    }

    public function testFieldsOfAReadableResourceAreReadable()
    {
        $acl = $this->newAcl('widget.get');

        $this->assertTrue($acl->isFieldActionAllowed('Widget', 'name', 'get'));
        $this->assertFalse($acl->isFieldActionAllowed('Gadget', 'name', 'get'));
        $this->assertFalse($acl->isFieldActionAllowed('Widget', 'name', 'update'));
    }

    public function testRecordFilterLimitsTheRows()
    {
        $params = ['aclWhere' => 'membership'];
        $this->newAcl('widget.get')->applyRecordScope('Widget', $params);
        $this->assertSame('(Widget.shared = 1)', $params['aclWhere']);

        $params = [];
        $this->newAcl('gizmo.get')->applyRecordScope('Gizmo', $params);
        $this->assertArrayNotHasKey('aclWhere', $params);
    }

    public function testRecordOutsideTheFilterIsDenied()
    {
        $acl = $this->newAcl('widget.get');
        $acl->assertRecordIdInScope('Widget', 'shared-widget');
        $acl->assertRecordIdInScope('Gizmo', 'any-gizmo');

        $this->expectException(UnAuthorized::class);
        $acl->assertRecordIdInScope('Widget', 'private-widget');
    }

    public function testEachKindIsLimitedByItsOwnRule()
    {
        $params = [];
        $runtime = $this->newAcl('shelf.get', 'runtime');
        $runtime->applyRecordScope('Shelf', $params);
        $this->assertSame('(Shelf.bound = 1)', $params['aclWhere']);
        $this->assertTrue($runtime->isModelActionAllowed('Shelf', 'get'));
        $runtime->assertRecordIdInScope('Shelf', 'bound-shelf');

        $params = [];
        $mnemosyne = $this->newAcl('shelf.get', 'mnemosyne');
        $mnemosyne->applyRecordScope('Shelf', $params);
        $this->assertSame('(Shelf.deleted = 0)', $params['aclWhere']);
        $this->assertTrue($mnemosyne->isModelActionAllowed('Shelf', 'get'));
        $mnemosyne->assertRecordIdInScope('Shelf', 'other-shelf');

        $this->assertFalse($this->newAcl('shelf.get', 'hermes')->isModelActionAllowed('Shelf', 'get'));

        $this->expectException(UnAuthorized::class);
        $runtime->assertRecordIdInScope('Shelf', 'other-shelf');
    }

    /**
     * A ServiceAcl over the test resources.
     *
     * @param  string|null $scope
     * @param  string      $kind
     * @param  array       $groups Authorization groups per model.
     * @return ServiceAcl
     */
    private function newAcl($scope, $kind = 'runtime', array $groups = ['Gizmo' => ['Widget']])
    {
        $access = new ServiceAccess(new class {
            public function getModelMeta($modelName)
            {
                $meta = [
                    'Widget' => ['acl' => ['service' => [
                        'actions' => ['get', 'create', 'update'],
                        'kinds' => ['runtime'],
                        'filter' => 'Widget.shared = 1',
                    ]]],
                    'Gizmo' => ['acl' => ['service' => ['actions' => ['get'], 'kinds' => ['runtime']]]],
                    'Gear' => ['acl' => ['service' => ['actions' => ['get', 'update'], 'kinds' => ['runtime']]]],
                    'Rotor' => ['acl' => ['service' => [
                        'actions' => ['update'],
                        'kinds' => ['runtime'],
                        'filter' => 'Rotor.clientId = :serviceClientId:',
                        'fields' => ['rotateSecret'],
                        'scopes' => ['update' => 'rotor.rotate'],
                    ]]],
                    'Sprocket' => ['acl' => ['service' => [
                        'actions' => ['create'],
                        'kinds' => ['hermes'],
                        'fields' => ['name'],
                    ]]],
                    'Cog' => [
                        'fields' => ['name' => [], 'serviceClientId' => ['system' => true]],
                        'acl' => ['service' => ['actions' => ['create'], 'kinds' => ['hermes'], 'fields' => ['name']]],
                    ],
                    'Shelf' => ['acl' => ['service' => [
                        ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Shelf.bound = 1'],
                        ['actions' => ['get'], 'kinds' => ['mnemosyne'], 'filter' => 'Shelf.deleted = 0'],
                    ]]],
                    'Gadget' => ['acl' => []],
                ];

                return $meta[$modelName] ?? [];
            }
        });

        $acl = new class(\Phalcon\Di\Di::getDefault(), $kind, $access, $groups) extends ServiceAcl {
            private $groups;

            public function __construct($di, $kind, $access, array $groups)
            {
                parent::__construct($di, $kind, $access, 'svc-self');
                $this->groups = $groups;
            }

            protected function getAuthorizationGroups($modelName)
            {
                return $this->groups[$modelName] ?? [];
            }

            protected function getRelatedModelName($modelAlias, $relName)
            {
                return ['gizmos' => 'Gizmo', 'gadgets' => 'Gadget'][$relName];
            }

            protected function isStructuralField($modelName, $field)
            {
                return false;
            }

            protected function recordMatchesFilter($modelName, $recordId, $filter)
            {
                if ($modelName === 'Rotor') {
                    return $recordId === 'own-rotor' && $this->filterBind($filter) === ['serviceClientId' => 'svc-self'];
                }

                if ($modelName === 'Shelf') {
                    return $filter === 'Shelf.deleted = 0' || $recordId === 'bound-shelf';
                }

                return $recordId === 'shared-widget';
            }
        };

        $acl->setTokenScope(new TokenScope($scope));
        return $acl;
    }
}
