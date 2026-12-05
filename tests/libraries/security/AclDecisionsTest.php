<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\Acl;
use Gaia\Libraries\Security\AclDecisions;
use Gaia\Libraries\Security\TokenScope;
use Gaia\MVC\Models\Permission;
use PHPUnit\Framework\TestCase;

/**
 * The resolved decision per catalog module action (RBAC D-081) is the one
 * `Acl` makes: the resolution mode decides missing rows and several roles
 * (D-014), scoped resources allow on all or members, and a scoped token
 * narrows it (D-064).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AclDecisionsTest extends TestCase
{
    private const CATALOG = [
        ['module' => 'issue', 'actions' => [
            ['action' => 'get', 'resourceName' => 'issue.get'],
            ['action' => 'create', 'resourceName' => 'issue.create'],
            ['action' => 'delete', 'resourceName' => 'issue.delete'],
        ]],
        ['module' => 'project', 'actions' => [
            ['action' => 'get', 'resourceName' => 'project.get'],
            ['action' => 'update', 'resourceName' => 'project.update'],
        ]],
        ['module' => 'broken', 'actions' => 'not-a-list'],
        ['module' => 'dupe', 'actions' => [
            ['action' => 'get', 'resourceName' => 'issue.get'],
            ['action' => 'none'],
            ['action' => 'odd', 'resourceName' => 'issue.title.get'],
        ]],
    ];

    /**
     * Rows per resource as two roles grant them: issue.get allowed by one and
     * denied by the other, issue.create denied, project.get members, no row
     * for issue.delete or project.update.
     */
    private const ROWS = [
        'issue.get' => [['allowed' => 1, 'roleId' => 'r1'], ['allowed' => 0, 'roleId' => 'r2']],
        'issue.create' => [['allowed' => 0, 'roleId' => 'r1']],
        'project.get' => [['allowed' => 2, 'roleId' => 'r1']],
    ];

    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\FactoryDefault::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
        $this->setRows(self::ROWS);
    }

    protected function tearDown(): void
    {
        Permission::clearEffectivePermissions();
        if (class_exists(\Phalcon\Di\FactoryDefault::class)) {
            new Acl(new \Phalcon\Di\FactoryDefault(), Acl::RESOLUTION_PERMISSIVE);
        }
    }

    public function testPermissiveAllowsMissingRowsAndAnyAllowingRole()
    {
        $this->assertSame([
            'issue' => ['create' => false, 'delete' => true, 'get' => true],
            'project' => ['get' => true, 'update' => true],
        ], $this->decisions(Acl::RESOLUTION_PERMISSIVE));
    }

    public function testRestrictiveDeniesMissingRowsAndAnyDenyingRole()
    {
        $this->assertSame([
            'issue' => ['create' => false, 'delete' => false, 'get' => false],
            'project' => ['get' => true, 'update' => false],
        ], $this->decisions(Acl::RESOLUTION_RESTRICTIVE));
    }

    public function testScopedResourceWithNoneIsDenied()
    {
        $this->setRows(['project.get' => [['allowed' => 0, 'roleId' => 'r1']]]);

        $this->assertFalse($this->decisions(Acl::RESOLUTION_PERMISSIVE)['project']['get']);
    }

    public function testScopedTokenDeniesWhatItsScopeDoesNotCover()
    {
        $decisions = $this->decisions(Acl::RESOLUTION_PERMISSIVE, new TokenScope('issue.*'));

        $this->assertSame([
            'issue' => ['create' => false, 'delete' => true, 'get' => true],
            'project' => ['get' => false, 'update' => false],
        ], $decisions);
    }

    public function testUnscopedTokenKeepsTheActorsDecisions()
    {
        $this->assertSame(
            $this->decisions(Acl::RESOLUTION_PERMISSIVE),
            $this->decisions(Acl::RESOLUTION_PERMISSIVE, new TokenScope('application'))
        );
    }

    public function testNoCatalogGivesNoDecisions()
    {
        $acl = new Acl(new \Phalcon\Di\FactoryDefault(), Acl::RESOLUTION_PERMISSIVE);

        $this->assertSame([], (new AclDecisions($acl, []))->resolve());
    }

    /**
     * @param  string          $mode
     * @param  TokenScope|null $scope
     * @return array
     */
    private function decisions($mode, ?TokenScope $scope = null)
    {
        $acl = new Acl(new \Phalcon\Di\FactoryDefault(), $mode);
        $acl->setTokenScope($scope);

        return (new AclDecisions($acl, self::CATALOG))->resolve();
    }

    /**
     * Stand in for `Permission::loadEffectivePermissions()` without a database.
     *
     * @param array $rows
     */
    private function setRows(array $rows)
    {
        $property = new \ReflectionProperty(Permission::class, 'effectivePermissions');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $rows);
    }
}
