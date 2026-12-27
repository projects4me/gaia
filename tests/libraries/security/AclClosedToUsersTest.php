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
 * Tests `acl.users` false (Rbac D-077): users and agents are refused the
 * resource whatever their permissions, services keep their opt-in. A list
 * in `acl.users` names the only actions users may perform (Agent runtime D-001).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclClosedToUsersTest extends TestCase
{
    private const META = [
        'Tick' => [
            'fields' => ['id' => ['name' => 'id', 'type' => 'char']],
            'acl' => [
                'users' => false,
                'service' => ['actions' => ['get', 'create'], 'kinds' => ['hermes']],
            ],
        ],
        'Note' => [
            'fields' => ['id' => ['name' => 'id', 'type' => 'char']],
            'acl' => ['users' => true],
        ],
        'Plain' => ['fields' => ['id' => ['name' => 'id', 'type' => 'char']]],
        'Report' => [
            'fields' => ['id' => ['name' => 'id', 'type' => 'char']],
            'acl' => [
                'users' => ['get'],
                'service' => ['actions' => ['get', 'create'], 'kinds' => ['runtime']],
            ],
        ],
    ];

    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\FactoryDefault::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
    }

    public function testAUserIsRefusedAResourceClosedToUsersEvenWhenEveryPermissionAllows()
    {
        $acl = $this->userAcl();

        $this->assertFalse($acl->isModelActionAllowed('Tick', 'get'));
        $this->assertFalse($acl->isModelActionAllowed('Tick', 'create'));
        $this->expectException(\Gaia\Exception\Access::class);
        $acl->checkModelAccess('Tick', 'create');
    }

    public function testOtherResourcesFollowThePermissionsAsBefore()
    {
        $acl = $this->userAcl();

        $this->assertTrue($acl->isModelActionAllowed('Note', 'get'));
        $this->assertTrue($acl->isModelActionAllowed('Plain', 'create'));
    }

    public function testAUserMayPerformOnlyTheActionsTheUsersListNames()
    {
        $acl = $this->userAcl();

        $this->assertTrue($acl->isModelActionAllowed('Report', 'get'));
        $this->assertFalse($acl->isModelActionAllowed('Report', 'create'));
        $this->assertFalse($acl->isModelActionAllowed('Report', 'update'));
        $this->assertFalse($acl->isModelActionAllowed('Report', 'delete'));
    }

    public function testAServiceIsNotBoundByTheUsersList()
    {
        $di = $this->di();
        $runtime = new ServiceAcl($di, 'runtime', new ServiceAccess($di->get('metaManager')), 'svc-runtime');
        $runtime->setTokenScope(new TokenScope('report.get report.create'));

        $this->assertTrue($runtime->isModelActionAllowed('Report', 'create'));
    }

    public function testAServiceKeepsItsOptIn()
    {
        $di = $this->di();
        $hermes = new ServiceAcl($di, 'hermes', new ServiceAccess($di->get('metaManager')), 'svc-hermes');
        $hermes->setTokenScope(new TokenScope('tick.get tick.create'));
        $ares = new ServiceAcl($di, 'ares', new ServiceAccess($di->get('metaManager')), 'svc-ares');
        $ares->setTokenScope(new TokenScope('tick.get tick.create'));

        $this->assertTrue($hermes->isModelActionAllowed('Tick', 'create'));
        $this->assertTrue($hermes->isModelActionAllowed('Tick', 'get'));
        $this->assertFalse($ares->isModelActionAllowed('Tick', 'create'));
    }

    /**
     * A user whose every permission row allows.
     *
     * @return Acl
     */
    private function userAcl()
    {
        return new class ($this->di()) extends Acl {
            protected function isResourceAllowed($resourceName)
            {
                return true;
            }
        };
    }

    private function di()
    {
        $di = new \Phalcon\Di\FactoryDefault();
        $di->set('metaManager', new class (self::META) {
            private $meta;

            public function __construct(array $meta)
            {
                $this->meta = $meta;
            }

            public function getModelMeta($modelName)
            {
                return $this->meta[$modelName] ?? [];
            }

            public function getModelGroups($modelName)
            {
                return $this->meta[$modelName]['acl']['groups'] ?? [];
            }

            public function getActionPermissions($modelName, $action)
            {
                return null;
            }

            public function isSystemField($modelName, $fieldName)
            {
                return false;
            }
        });

        return $di;
    }
}
