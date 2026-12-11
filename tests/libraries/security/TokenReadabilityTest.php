<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\Acl;
use Gaia\Libraries\Security\TokenReadability;
use Gaia\MVC\Models\Permission;
use PHPUnit\Framework\TestCase;

/**
 * Introspection's readability of a token (RBAC D-085) is the decision the
 * token's own request gets: the actor's role permissions and field ACL under
 * the resolution mode, narrowed by the token's scope and its hard exclusions
 * (D-064), and a service token's resource opt-ins (D-066).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TokenReadabilityTest extends TestCase
{
    private const USER_ID = 'unit-treadable-user';

    private const READABLE = [
        'issue' => ['subject', 'description'],
        'doc' => ['title'],
    ];

    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\FactoryDefault::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
        $this->setRows([]);
    }

    protected function tearDown(): void
    {
        Permission::clearEffectivePermissions();
        if (class_exists(\Phalcon\Di\FactoryDefault::class)) {
            new Acl(\Phalcon\Di\Di::getDefault(), Acl::RESOLUTION_PERMISSIVE);
        }
    }

    public function testAUserWithoutDocGetReadsNoDocNorItsFields()
    {
        $this->setRows(['doc.get' => [['allowed' => 0, 'roleId' => 'r1']]]);

        $readable = $this->forUser('application');

        $this->assertSame(['get' => false, 'fields' => ['title' => false]], $readable['doc']);
        $this->assertTrue($readable['issue']['get']);
    }

    public function testARoleThatHidesAFieldHidesOnlyThatField()
    {
        $this->setRows(['issue.description.get' => [['allowed' => 0, 'roleId' => 'r1']]]);

        $this->assertSame(
            ['get' => true, 'fields' => ['subject' => true, 'description' => false]],
            $this->forUser('application')['issue']
        );
    }

    public function testATokenScopedToDocsReadsNoIssues()
    {
        $readable = $this->forUser('doc.*');

        $this->assertSame(['get' => false, 'fields' => ['subject' => false, 'description' => false]], $readable['issue']);
        $this->assertSame(['get' => true, 'fields' => ['title' => true]], $readable['doc']);
    }

    public function testAnUnscopedTokenKeepsTheActorsAcl()
    {
        $this->assertSame([
            'issue' => ['get' => true, 'fields' => ['subject' => true, 'description' => true]],
            'doc' => ['get' => true, 'fields' => ['title' => true]],
        ], $this->forUser('application'));
    }

    public function testAScopeCannotReachTheHardExclusions()
    {
        $readable = (new TokenReadability())->forUser(self::USER_ID, '*.*', ['serviceclient' => ['name']]);

        $this->assertSame(['serviceclient' => ['get' => false, 'fields' => ['name' => false]]], $readable);
    }

    public function testAServiceTokenIsJudgedByItsKindsOptInsAndScope()
    {
        $readable = (new TokenReadability())->forService('mnemosyne', 'unit-treadable-svc', 'issue.get', self::READABLE);

        $this->assertTrue($readable['issue']['get']);
        $this->assertTrue($readable['issue']['fields']['subject']);
        $this->assertSame(['get' => false, 'fields' => ['title' => false]], $readable['doc']);
    }

    public function testAServiceKindWithoutAnOptInReadsNothing()
    {
        $readable = (new TokenReadability())->forService('hermes', 'unit-treadable-svc', 'issue.get', self::READABLE);

        $this->assertFalse($readable['issue']['get']);
        $this->assertFalse($readable['issue']['fields']['subject']);
    }

    public function testTheRequestsOwnPermissionsAreLeftAsTheyWere()
    {
        $this->setRows(['doc.get' => [['allowed' => 1, 'roleId' => 'r1']]]);
        $before = Permission::snapshotEffectivePermissions();

        $this->forUser('application');

        $this->assertSame($before, Permission::snapshotEffectivePermissions());
    }

    /**
     * @param  string $scope
     * @return array
     */
    private function forUser($scope)
    {
        new Acl(\Phalcon\Di\Di::getDefault(), Acl::RESOLUTION_PERMISSIVE);

        return (new TokenReadability())->forUser(self::USER_ID, $scope, self::READABLE);
    }

    /**
     * Stand in for the user's permission rows without a database: the
     * loaded-user cache makes `Permission::loadEffectivePermissions()` keep them.
     *
     * @param array $rows
     */
    private function setRows(array $rows)
    {
        foreach (['effectivePermissions' => $rows, 'loadedUserId' => self::USER_ID] as $name => $value) {
            $property = new \ReflectionProperty(Permission::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $value);
        }
    }
}
