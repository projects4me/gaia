<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorRegistry;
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

    private function behavior(bool $admin = true, bool $nameTaken = false): integrationconnectionBehavior
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $registry = ConnectorRegistry::fromFile(__DIR__ . '/../../libraries/integrations/fixtures/integrations.php');
        $credentials = new ConnectionCredentials(new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));

        return new class ($registry, $credentials, $admin, $nameTaken) extends integrationconnectionBehavior {
            private bool $admin;
            private bool $taken;

            public function __construct($registry, $credentials, bool $admin, bool $taken)
            {
                parent::__construct($registry, $credentials);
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
        $model = $this->model($this->values());

        $this->assertFalse($this->behavior(true, true)->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('already exists', $model->messages[0]);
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
}
