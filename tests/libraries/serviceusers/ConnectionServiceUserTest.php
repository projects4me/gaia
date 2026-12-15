<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Serviceusers;

use Gaia\Libraries\Agents\AgentUserPolicy;
use Gaia\Libraries\Serviceusers\ConnectionServiceUser;
use Gaia\Libraries\Security\AgentLoginGuard;
use Gaia\MVC\Models\User;
use Gaia\MVC\REST\Controllers\Components\IntegrationServiceUserComponent;
use Gaia\Tests\Libraries\Security\AgentTestFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Tests a connection's service user (Integrations D-004): created as an integration user that cannot sign in or get
 * a client-credentials token, renamed with its connection and deactivated when the connection is deleted.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Serviceusers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionServiceUserTest extends TestCase
{
    private const ISSUER_ID = 'test-user-conn-su-issuer';
    private const USER_ID = 'test-conn-service-user';
    private const CLIENT_ID = 'conn-su-unit-client';

    public static function setUpBeforeClass(): void
    {
        global $currentUser;

        AgentTestFixtures::ensureHumanUser(self::ISSUER_ID, 'conn-su-issuer@gaia.test');
        $currentUser = User::findFirstById(self::ISSUER_ID);
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
        AgentTestFixtures::deleteUser(self::ISSUER_ID);
    }

    protected function setUp(): void
    {
        self::cleanUp();
    }

    public function testNameIsTheConnectionNameWithASuffixThatAlwaysFits()
    {
        $this->assertSame('GitHub integration', ConnectionServiceUser::nameFor(' GitHub '));

        $long = ConnectionServiceUser::nameFor(str_repeat('a', 100));
        $this->assertSame(ConnectionServiceUser::NAME_LENGTH, mb_strlen($long));
        $this->assertStringEndsWith(' integration', $long);
    }

    public function testProvisionCreatesAnActiveIntegrationUser()
    {
        (new ConnectionServiceUser())->provision(self::USER_ID, 'GitHub');

        $user = User::findFirstById(self::USER_ID);
        $this->assertNotFalse($user);
        $this->assertSame(User::TYPE_INTEGRATION, $user->type);
        $this->assertTrue($user->isIntegration());
        $this->assertSame('GitHub integration', $user->name);
        $this->assertSame(ConnectionServiceUser::ACTIVE, $user->accountStatus);
        $this->assertSame('connection-' . self::USER_ID . '@integration.invalid', $user->email);
    }

    public function testProvisionRenamesAnExistingServiceUser()
    {
        $serviceUser = new ConnectionServiceUser();
        $serviceUser->provision(self::USER_ID, 'GitHub');
        $serviceUser->provision(self::USER_ID, 'GitHub Enterprise');

        $this->assertSame('GitHub Enterprise integration', User::findFirstById(self::USER_ID)->name);
    }

    public function testDeactivateMakesTheUserInactive()
    {
        $serviceUser = new ConnectionServiceUser();
        $serviceUser->provision(self::USER_ID, 'GitHub');
        $serviceUser->deactivate(self::USER_ID);

        $user = User::findFirstById(self::USER_ID);
        $this->assertSame(ConnectionServiceUser::INACTIVE, $user->accountStatus);
        $this->assertSame('0', (string) (int) $user->deleted);
    }

    public function testDeactivateIgnoresAMissingUser()
    {
        (new ConnectionServiceUser())->deactivate('');
        (new ConnectionServiceUser())->deactivate('no-such-service-user');

        $this->addToAssertionCount(1);
    }

    public function testPasswordGrantIsRefused()
    {
        (new ConnectionServiceUser())->provision(self::USER_ID, 'GitHub');

        $this->expectException(\Gaia\Exception\UnAuthorized::class);
        $this->expectExceptionMessage(AgentLoginGuard::INTEGRATION_LOGIN_ERROR);

        AgentLoginGuard::assertPasswordGrantAllowed(User::findFirstById(self::USER_ID));
    }

    public function testClientCredentialsAreRefused()
    {
        (new ConnectionServiceUser())->provision(self::USER_ID, 'GitHub');
        \Phalcon\Di\Di::getDefault()->get('db')->execute(
            "INSERT INTO oauth_clients (id, client_id, client_secret, redirect_uri, grant_types, scope, user_id)
             VALUES ('conn-su-unit-client', ?, 'x', '', 'client_credentials', NULL, ?)",
            [self::CLIENT_ID, self::USER_ID]
        );

        $this->expectException(\Gaia\Exception\UnAuthorized::class);
        $this->expectExceptionMessage(AgentLoginGuard::CLIENT_NOT_AGENT_ERROR);

        AgentLoginGuard::assertClientCredentialsAllowed(self::CLIENT_ID);
    }

    public function testAPasswordCannotBeSet()
    {
        (new ConnectionServiceUser())->provision(self::USER_ID, 'GitHub');

        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('An integration service user cannot have a password.');

        (new AgentUserPolicy())->assertUpdatable(User::findFirstById(self::USER_ID), ['password' => 'secret123']);
    }

    public function testProvisionRestoresADeletedServiceUser()
    {
        $serviceUser = new ConnectionServiceUser();
        $serviceUser->provision(self::USER_ID, 'GitHub');
        \Phalcon\Di\Di::getDefault()->get('db')->execute(
            'UPDATE users SET deleted = 1, "accountStatus" = ? WHERE id = ?',
            [ConnectionServiceUser::INACTIVE, self::USER_ID]
        );

        $serviceUser->provision(self::USER_ID, 'GitHub Cloud');

        $row = \Phalcon\Di\Di::getDefault()->get('db')->fetchOne(
            'SELECT deleted, "accountStatus", name FROM users WHERE id = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::USER_ID]
        );
        $this->assertSame(0, (int) $row['deleted']);
        $this->assertSame(ConnectionServiceUser::ACTIVE, $row['accountStatus']);
        $this->assertSame('GitHub Cloud integration', $row['name']);
    }

    public function testAnEmptyConnectionNameGivesNoLeadingSpace()
    {
        $this->assertSame('integration', ConnectionServiceUser::nameFor('   '));
    }

    public function testTheStatusOfAServiceUserCannotBeChangedThroughTheUserEndpoint()
    {
        (new ConnectionServiceUser())->provision(self::USER_ID, 'GitHub');
        $user = User::findFirstById(self::USER_ID);

        (new AgentUserPolicy())->assertUpdatable($user, ['accountStatus' => ConnectionServiceUser::ACTIVE]);

        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('The accountStatus of an integration service user follows its connection.');

        (new AgentUserPolicy())->assertUpdatable($user, ['accountStatus' => ConnectionServiceUser::INACTIVE]);
    }

    public function testTheComponentProvisionsTheSavedConnectionsUser()
    {
        $component = new IntegrationServiceUserComponent();
        $event = new \Phalcon\Events\Event('afterCreateInTransaction', null);
        $connection = (object) ['serviceUserId' => self::USER_ID, 'name' => 'Jira'];

        $component->afterCreateInTransaction($event, null, $connection);
        $this->assertSame('Jira integration', User::findFirstById(self::USER_ID)->name);

        $connection->name = 'Jira Cloud';
        $component->afterUpdateInTransaction($event, null, $connection);
        $this->assertSame('Jira Cloud integration', User::findFirstById(self::USER_ID)->name);
    }

    private static function cleanUp(): void
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute("DELETE FROM oauth_clients WHERE id = 'conn-su-unit-client'");
        $db->execute('DELETE FROM users WHERE id = ?', [self::USER_ID]);
    }
}
