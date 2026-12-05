<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components;

use Gaia\Libraries\Security\Acl;
use Gaia\MVC\Models\Permission;
use Gaia\MVC\REST\Controllers\Components\AclDecisionsComponent;
use PHPUnit\Framework\TestCase;

/**
 * AclDecisionsComponent adds `aclDecisions` (RBAC D-081) to the current user's
 * own record only: not to other users, lists, or requests without a user ACL.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclDecisionsComponentTest extends TestCase
{
    private $previousUser;
    private $previousSettings;

    protected function setUp(): void
    {
        global $currentUser, $settings;

        if (!class_exists(\Phalcon\Di\FactoryDefault::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }

        $this->previousUser = $currentUser;
        $this->previousSettings = $settings;
        $currentUser = (object) ['id' => 'me-1'];
        $settings = ['system' => ['acl' => ['moduleActions' => new \Phalcon\Config\Config([
            ['module' => 'issue', 'actions' => [
                ['action' => 'get', 'resourceName' => 'issue.get'],
                ['action' => 'delete', 'resourceName' => 'issue.delete'],
            ]],
        ])]]];

        $property = new \ReflectionProperty(Permission::class, 'effectivePermissions');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, ['issue.delete' => [['allowed' => 0, 'roleId' => 'r1']]]);
    }

    protected function tearDown(): void
    {
        global $currentUser, $settings;

        $currentUser = $this->previousUser;
        $settings = $this->previousSettings;
        Permission::clearEffectivePermissions();
    }

    public function testAddsDecisionsToTheCurrentUsersRecord()
    {
        $out = $this->run_(['data' => $this->user('me-1')], $this->acl());

        $this->assertSame(
            ['issue' => ['delete' => false, 'get' => true]],
            $out['data']['attributes']['aclDecisions']
        );
        $this->assertSame('Me', $out['data']['attributes']['name']);
    }

    public function testLeavesOtherUsersRecordsAlone()
    {
        $out = $this->run_(['data' => $this->user('other-1')], $this->acl());

        $this->assertArrayNotHasKey('aclDecisions', $out['data']['attributes']);
    }

    public function testLeavesListsAlone()
    {
        $out = $this->run_(['data' => [$this->user('me-1')]], $this->acl());

        $this->assertArrayNotHasKey('aclDecisions', $out['data'][0]['attributes']);
    }

    public function testLeavesTheRecordAloneWithoutAnAclOrAUser()
    {
        global $currentUser;

        $out = $this->run_(['data' => $this->user('me-1')], null);
        $this->assertArrayNotHasKey('aclDecisions', $out['data']['attributes']);

        $currentUser = null;
        $out = $this->run_(['data' => $this->user('me-1')], $this->acl());
        $this->assertArrayNotHasKey('aclDecisions', $out['data']['attributes']);
    }

    private function acl()
    {
        return new Acl(new \Phalcon\Di\FactoryDefault(), Acl::RESOLUTION_PERMISSIVE);
    }

    private function user($id)
    {
        return ['type' => 'user', 'id' => $id, 'attributes' => ['name' => 'Me']];
    }

    private function run_(array $finalData, $acl)
    {
        $di = new \Phalcon\Di\Di();
        if ($acl !== null) {
            $di->set('acl', $acl);
        }

        $controller = new class ($di) {
            public $finalData;
            private $di;

            public function __construct($di)
            {
                $this->di = $di;
            }

            public function getDI()
            {
                return $this->di;
            }
        };
        $controller->finalData = $finalData;

        (new AclDecisionsComponent())->afterRead(new \Phalcon\Events\Event('rest:afterRead', $controller), $controller);

        return $controller->finalData;
    }
}
