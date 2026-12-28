<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Integrations\HookSecret;
use Gaia\Libraries\Integrations\Webhooks\CallbackUrl;
use Gaia\Libraries\Utils\SettingsCipher;
use Gaia\MVC\Models\Behaviors\integrationwebhookBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests integrationwebhookBehavior (Integrations D-016) with the lookups replaced, so no database is read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationwebhookBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    private const URL = 'https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=s3cret';

    private SettingsCipher $cipher;

    protected function setUp(): void
    {
        $this->cipher = new SettingsCipher(base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    }

    private function behavior(bool $admin = true, ?array $connection = null, bool $taken = false): integrationwebhookBehavior
    {
        $connection = $connection ?? ['workspaceId' => 'w1', 'hookSecret' => HookSecret::hash('s3cret')];

        return new class ($admin, $connection, $taken, $this->cipher) extends integrationwebhookBehavior {
            private bool $admin;
            private array $found;
            private bool $taken;

            public function __construct(bool $admin, array $found, bool $taken, SettingsCipher $cipher)
            {
                parent::__construct($cipher);
                $this->admin = $admin;
                $this->found = $found;
                $this->taken = $taken;
            }

            protected function authorize()
            {
                if (!$this->admin) {
                    throw new \Gaia\Exception\Access(self::NOT_ALLOWED);
                }
            }

            protected function connection($connectionId)
            {
                return $this->found === [] ? null : $this->found;
            }

            protected function scopeTaken($connectionId, $scope)
            {
                return $this->taken;
            }
        };
    }

    public function testACreateTakesOnlyTheClientFieldsAndStartsPending()
    {
        $model = $this->model([
            'connectionId' => ' c1 ', 'scope' => ' board-1 ', 'callbackUrl' => self::URL, 'workspaceId' => 'w1',
            'status' => 'active', 'remoteWebhookId' => 'forged', 'error' => 'forged', 'handshakeSecret' => 'forged',
        ]);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('c1', $model->connectionId);
        $this->assertSame('w1', $model->workspaceId);
        $this->assertSame('board-1', $model->scope);
        $this->assertSame('pending', $model->status);
        $this->assertNull($model->remoteWebhookId);
        $this->assertNull($model->error);
        $this->assertNull($model->handshakeSecret);
    }

    public function testANonAdminIsDeniedCreateAndDelete()
    {
        foreach (['beforeValidationOnCreate' => [], 'beforeValidationOnUpdate' => ['isDeleting' => true]] as $event => $values) {
            try {
                $this->behavior(false)->notify($event, $this->model($values + ['connectionId' => 'c1']));
                $this->fail("{$event} should be denied");
            } catch (\Gaia\Exception\Access $e) {
                $this->assertSame(integrationwebhookBehavior::NOT_ALLOWED, $e->getMessage());
            }
        }
    }

    public function testACreateIsRefusedForAMissingConnectionAnotherWorkspaceScopeOrBadUrl()
    {
        $cases = [
            [$this->behavior(true, []), ['connectionId' => 'gone', 'scope' => 'b', 'callbackUrl' => self::URL], 'existing integration connection'],
            [$this->behavior(), ['connectionId' => 'c1', 'workspaceId' => 'w2', 'scope' => 'b', 'callbackUrl' => self::URL], "connection's workspace"],
            [$this->behavior(), ['connectionId' => 'c1', 'scope' => ' ', 'callbackUrl' => self::URL], 'scope is required'],
            [$this->behavior(), ['connectionId' => 'c1', 'scope' => str_repeat('b', 256), 'callbackUrl' => self::URL], '255 characters'],
            [$this->behavior(), ['connectionId' => 'c1', 'scope' => 'b', 'callbackUrl' => str_replace('s3cret', 'other', self::URL)], CallbackUrl::WRONG_SECRET],
            [$this->behavior(), ['connectionId' => 'c1', 'scope' => 'b', 'callbackUrl' => '/api/v1/integrationhook?connection=c1&secret=s3cret'], CallbackUrl::NOT_HTTPS],
            [$this->behavior(true, null, true), ['connectionId' => 'c1', 'scope' => 'b', 'callbackUrl' => self::URL], 'already has a webhook'],
        ];
        foreach ($cases as [$behavior, $values, $expected]) {
            $model = $this->model($values);

            $this->assertFalse($behavior->notify('beforeValidationOnCreate', $model));
            $this->assertStringContainsString($expected, $model->messages[0]);
        }
    }

    public function testASystemUpdateKeepsTheClientFieldsAndEncryptsTheHandshakeSecret()
    {
        $snapshot = ['connectionId' => 'c1', 'workspaceId' => 'w1', 'scope' => 'b', 'callbackUrl' => self::URL, 'handshakeSecret' => null];
        $model = $this->model(['status' => 'active', 'handshakeSecret' => 'hs'] + $snapshot, $snapshot);

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $model));
        $this->assertTrue(SettingsCipher::isEncrypted($model->handshakeSecret));
        $this->assertSame('hs', $this->cipher->decrypt($model->handshakeSecret));

        $stored = $model->handshakeSecret;
        $again = $this->model(['status' => 'failed', 'handshakeSecret' => $stored] + $snapshot, ['handshakeSecret' => $stored] + $snapshot);
        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $again));
        $this->assertSame($stored, $again->handshakeSecret);
    }

    public function testASystemUpdateCannotChangeTheClientFieldsOrSetAnUnknownStatus()
    {
        $snapshot = ['connectionId' => 'c1', 'workspaceId' => 'w1', 'scope' => 'b', 'callbackUrl' => self::URL];
        foreach (['connectionId' => 'c2', 'workspaceId' => 'w2', 'scope' => 'b2', 'callbackUrl' => 'https://x/'] as $field => $value) {
            $model = $this->model([$field => $value, 'status' => 'active'] + $snapshot, $snapshot);

            $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
            $this->assertStringContainsString("The {$field} of an integration webhook cannot be changed", $model->messages[0]);
        }
        $model = $this->model(['status' => 'gone'] + $snapshot, $snapshot);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringContainsString('status must be one of', $model->messages[0]);
    }
}
