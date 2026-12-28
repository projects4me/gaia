<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\HookSecret;
use Gaia\Libraries\Integrations\IssuedHookSecrets;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookInvalidation;
use Gaia\Libraries\Utils\SettingsCipher;
use Gaia\MVC\Models\Behaviors\integrationconnectionBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests integrationconnectionBehavior (Integrations D-003) with the registry and credentials injected and the
 * lookups replaced, so no database is read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationconnectionBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    private IssuedHookSecrets $issued;

    protected function setUp(): void
    {
        $this->issued = new IssuedHookSecrets();
    }

    private function behavior(bool $admin = true, bool $nameTaken = false): integrationconnectionBehavior
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $registry = ConnectorRegistry::fromFile(__DIR__ . '/../../libraries/integrations/fixtures/integrations.php');
        $credentials = new ConnectionCredentials(new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));

        return new class ($registry, $credentials, $this->issued, $admin, $nameTaken) extends integrationconnectionBehavior {
            private bool $admin;
            private bool $taken;

            public function __construct($registry, $credentials, $issued, bool $admin, bool $taken)
            {
                parent::__construct($registry, $credentials, $issued);
                $this->admin = $admin;
                $this->taken = $taken;
            }

            protected function authorize()
            {
                if (!$this->admin) {
                    throw new \Gaia\Exception\Access(self::NOT_ALLOWED);
                }
            }

            protected function workspaceExists($workspaceId)
            {
                return $workspaceId !== 'missing';
            }

            protected function nameTaken($workspaceId, $name, $exceptId)
            {
                return $this->taken;
            }

            protected function checkOwner($model, $isCreate)
            {
                return true;
            }
        };
    }

    private function values(array $over = []): array
    {
        return $over + [
            'workspaceId' => 'w1',
            'connectorKey' => 'fake',
            'connectorVersion' => '1',
            'name' => ' Fake ',
            'config' => ['baseUrl' => 'https://fake.example.com'],
            'credentials' => ['token' => 'valid-token'],
        ];
    }

    public function testACreateStoresEncryptedCredentialsAndDefaults()
    {
        $model = $this->model($this->values());

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('Fake', $model->name);
        $this->assertSame('active', $model->status);
        $this->assertSame(0, $model->failureStreak);
        $this->assertSame('{"baseUrl":"https:\/\/fake.example.com"}', $model->config);
        $this->assertStringNotContainsString('valid-token', $model->credentials);
        $this->assertArrayHasKey('token', json_decode($model->credentials, true));
    }

    public function testANonAdminIsDenied()
    {
        $this->expectException(\Gaia\Exception\Access::class);
        $this->behavior(false)->notify('beforeValidationOnCreate', $this->model($this->values()));
    }

    public function testRefusals()
    {
        $cases = [
            ['connectorKey must be the key of a registered connector', ['connectorKey' => 'nope']],
            ['connectorVersion must be a registered version', ['connectorVersion' => '9']],
            ['workspaceId must be the id of an existing workspace', ['workspaceId' => 'missing']],
            ['name is required', ['name' => ' ']],
            ['status must be one of', ['status' => 'bogus']],
            ['config must be a JSON object', ['config' => '[1]']],
            ['credentials needs the secret token', ['credentials' => []]],
            ['config needs the field baseUrl', ['config' => []]],
        ];
        foreach ($cases as [$message, $over]) {
            $model = $this->model($this->values($over));
            $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model), $message);
            $this->assertStringContainsString($message, $model->messages[0]);
        }
    }

    public function testADuplicateNameIsRefused()
    {
        $model = $this->model($this->values(['id' => 'c-dup']));

        $this->assertFalse($this->behavior(true, true)->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('already exists', $model->messages[0]);
        $this->assertNull($this->issued->take('c-dup'), 'a refused create issues no hook secret');
    }

    public function testWorkspaceKeyAndVersionAreFixedAfterCreate()
    {
        foreach (['workspaceId' => 'w2', 'connectorKey' => 'other', 'connectorVersion' => '2'] as $field => $value) {
            $stored = $this->values(['status' => 'active', 'failureStreak' => 0, 'credentials' => '{}']);
            $model = $this->model([$field => $value] + $stored, $stored);

            $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model), $field);
            $this->assertStringContainsString('cannot be changed', $model->messages[0]);
        }
    }

    public function testAnUpdateWithoutCredentialsKeepsTheStoredSecret()
    {
        $behavior = $this->behavior();
        $created = $this->model($this->values());
        $behavior->notify('beforeValidationOnCreate', $created);
        $stored = ['workspaceId' => 'w1', 'connectorKey' => 'fake', 'connectorVersion' => '1', 'name' => 'Fake',
            'config' => $created->config, 'credentials' => $created->credentials, 'status' => 'active', 'failureStreak' => 0];

        $model = $this->model(['credentials' => ['token' => ''], 'name' => 'Renamed'] + $stored, $stored);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $this->assertSame($created->credentials, $model->credentials);
    }

    public function testACreateGetsAServerSetServiceUserId()
    {
        $model = $this->model($this->values(['serviceUserId' => 'client-chosen']));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertNotSame('client-chosen', $model->serviceUserId);
        $this->assertNotEmpty($model->serviceUserId);
    }

    public function testTheServiceUserIdIsFixedOnceSet()
    {
        $stored = $this->values(['status' => 'active', 'failureStreak' => 0, 'credentials' => '{}', 'serviceUserId' => 'su-1']);
        $model = $this->model(['serviceUserId' => 'su-2'] + $stored, $stored);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringContainsString('service user of a connection cannot be changed', $model->messages[0]);
    }

    public function testAnUpdateGivesAConnectionWithoutAServiceUserOne()
    {
        $stored = $this->values(['status' => 'active', 'failureStreak' => 0, 'credentials' => '{}', 'serviceUserId' => null]);
        $model = $this->model(['serviceUserId' => 'client-chosen'] + $stored, $stored);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertNotSame('client-chosen', $model->serviceUserId);
        $this->assertNotEmpty($model->serviceUserId);
    }

    public function testACreateIssuesAHookSecretAndStoresOnlyItsHash()
    {
        $model = $this->model($this->values(['id' => 'c1', 'hookSecret' => 'chosen-by-client']));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $secret = $this->issued->take('c1');
        $this->assertNotNull($secret);
        $this->assertSame(HookSecret::hash($secret), $model->hookSecret);
        $this->assertNull($this->issued->take('c1'), 'the plain secret is handed out once');
    }

    public function testAnUpdateKeepsResetsOrRefusesTheHookSecret()
    {
        $stored = $this->values(['id' => 'c2', 'status' => 'active', 'failureStreak' => 0, 'credentials' => '{}', 'hookSecret' => HookSecret::hash('old')]);

        $kept = $this->model(['name' => 'Renamed'] + $stored, $stored);
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $kept));
        $this->assertSame(HookSecret::hash('old'), $kept->hookSecret);
        $this->assertNull($this->issued->take('c2'));

        $unasked = $this->model(['hookSecret' => null] + $stored, $stored);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $unasked), 'a reset the request did not ask for');
        $this->assertStringContainsString('hookSecret can only be reset', $unasked->messages[0]);
        $this->assertNull($this->issued->take('c2'));

        $this->issued->requestReset('c2');
        $reset = $this->model(['hookSecret' => null] + $stored, $stored);
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $reset));
        $secret = $this->issued->take('c2');
        $this->assertNotNull($secret);
        $this->assertSame(HookSecret::hash($secret), $reset->hookSecret);

        $chosen = $this->model(['hookSecret' => 'mine'] + $stored, $stored);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $chosen), 'a chosen value, even with a reset asked for');
        $this->assertStringContainsString('hookSecret can only be reset', $chosen->messages[0]);
    }

    public function testAConnectionWithoutAHookSecretKeepsNoneUntilAResetIsAsked()
    {
        $stored = $this->values(['id' => 'c3', 'status' => 'active', 'failureStreak' => 0, 'credentials' => '{}', 'hookSecret' => null]);

        $saved = $this->model(['name' => 'Renamed'] + $stored, $stored);
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $saved));
        $this->assertNull($saved->hookSecret, 'an ordinary save issues no secret that no response would show');
        $this->assertNull($this->issued->take('c3'));

        $this->issued->requestReset('c3');
        $reset = $this->model(['hookSecret' => null] + $stored, $stored);
        $this->assertTrue($this->behavior()->notify('beforeValidationOnUpdate', $reset));
        $this->assertSame(HookSecret::hash((string) $this->issued->take('c3')), $reset->hookSecret);
    }

    public function testOnlyAHookSecretResetMarksTheRemoteWebhooksFailed()
    {
        $invalidation = new class extends RemoteWebhookInvalidation {
            public array $connections = [];

            public function afterSecretReset(string $connectionId): int
            {
                $this->connections[] = $connectionId;
                return 1;
            }
        };
        $behavior = new class (null, null, $this->issued, $invalidation) extends integrationconnectionBehavior {
            private RemoteWebhookInvalidation $invalidation;

            public function __construct($registry, $credentials, $issued, RemoteWebhookInvalidation $invalidation)
            {
                parent::__construct($registry, $credentials, $issued);
                $this->invalidation = $invalidation;
            }

            protected function webhookInvalidation(): RemoteWebhookInvalidation
            {
                return $this->invalidation;
            }
        };

        $behavior->notify('afterUpdate', $this->model(['id' => 'c4']));
        $this->issued->requestReset('c4');
        $behavior->notify('afterUpdate', $this->model(['id' => 'c4', 'isDeleting' => true]));
        $this->assertSame([], $invalidation->connections, 'an ordinary save or a delete leaves the webhooks alone');

        $behavior->notify('afterUpdate', $this->model(['id' => 'c4']));
        $this->assertSame(['c4'], $invalidation->connections);
    }
}
