<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Workflows\SideEffectClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the connector contract's values (descriptors, limits, the connection, webhook requests and events),
 * the fake connector's test and webhook paths, and the guard that connectors never touch Gaia models.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorContractTest extends TestCase
{
    /**
     * The fake connector's description lists its fields, secret fields and scopes.
     *
     * @return void
     */
    public function testDescription()
    {
        $description = (new FakeConnector())->describe();

        $this->assertSame('fake', $description->key());
        $this->assertSame(['api_token'], $description->authTypes());
        $this->assertSame(['baseUrl', 'scopes', 'token', 'webhookSecret'], array_keys($description->configFields()));
        $this->assertSame(['token', 'webhookSecret'], $description->secretFieldNames());
        $this->assertSame(['items:read', 'items:write'], $description->requiredScopes());
        $this->assertSame(2, (new FakeConnector())->limits()->concurrencyPerConnection());
    }

    /**
     * A description needs a valid key, a version and an auth type, and each field once.
     *
     * @dataProvider invalidDescriptions
     * @param callable $build
     * @return void
     */
    public function testRefusesAnInvalidDescription(callable $build)
    {
        $this->expectException(\InvalidArgumentException::class);
        $build();
    }

    /**
     * @return array
     */
    public static function invalidDescriptions(): array
    {
        return [
            'key' => [function () {
                new ConnectorDescription('Git Hub', 'GitHub', '1', ['github_app']);
            }],
            'version' => [function () {
                new ConnectorDescription('github', 'GitHub', ' ', ['github_app']);
            }],
            'auth type' => [function () {
                new ConnectorDescription('github', 'GitHub', '1', []);
            }],
            'duplicate field' => [function () {
                new ConnectorDescription('github', 'GitHub', '1', ['github_app'], [new ConfigField('a', 'A'), new ConfigField('a', 'A')]);
            }],
            'field type' => [function () {
                new ConfigField('a', 'A', 'blob');
            }],
        ];
    }

    /**
     * An operation reaches the external system, so only the external side-effect classes are allowed.
     *
     * @return void
     */
    public function testOperationMustBeExternal()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be external_read or external_write');
        new OperationDescriptor('create_item', [], [], SideEffectClass::INTERNAL_WRITE);
    }

    /**
     * Business outcomes must be names.
     *
     * @return void
     */
    public function testOperationOutcomesMustBeNames()
    {
        $this->expectException(\InvalidArgumentException::class);
        new OperationDescriptor('create_item', [], [], SideEffectClass::EXTERNAL_WRITE, ['Already Exists']);
    }

    /**
     * Limits refuse timeouts and concurrency out of range and statuses that are not errors.
     *
     * @return void
     */
    public function testLimitsAreChecked()
    {
        $this->assertSame([409], (new ConnectorLimits(3, 15, 1, [409, 409]))->retryableStatuses());
        foreach ([[0, 15, 1, []], [5, 3, 1, []], [3, 15, 0, []], [3, 15, 1, [200]]] as $args) {
            try {
                new ConnectorLimits(...$args);
                $this->fail('Accepted ' . json_encode($args));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /**
     * The connection gives its config and secrets, but keeps the secrets out of dumps and serialization.
     *
     * @return void
     */
    public function testConnectionHidesItsSecrets()
    {
        $connection = new ConnectorConnection('c1', ['baseUrl' => 'https://fake.test'], ['token' => 'shh']);

        $this->assertSame('https://fake.test', $connection->config('baseUrl'));
        $this->assertSame('x', $connection->config('missing', 'x'));
        $this->assertSame('shh', $connection->secret('token'));
        $this->assertNull($connection->secret('missing'));
        $this->assertStringNotContainsString('shh', print_r($connection, true));

        $this->expectException(\LogicException::class);
        serialize($connection);
    }

    /**
     * test() reports refused credentials and missing scopes; it passes only with both right.
     *
     * @return void
     */
    public function testConnectionTest()
    {
        $connector = new FakeConnector();

        $refused = $connector->test(new ConnectorConnection('c1', [], ['token' => 'wrong']));
        $this->assertFalse($refused->passed());
        $this->assertFalse($refused->credentialsValid());

        $partial = $connector->test(new ConnectorConnection('c1', ['scopes' => 'items:read'], ['token' => FakeConnector::VALID_TOKEN]));
        $this->assertFalse($partial->passed());
        $this->assertSame(['items:write'], $partial->missingScopes());

        $ok = $connector->test(new ConnectorConnection('c1', ['scopes' => 'items:read, items:write'], ['token' => FakeConnector::VALID_TOKEN]));
        $this->assertTrue($ok->passed());
    }

    /**
     * A webhook verifies only with the connection's secret and parses to its delivery id, type and payload.
     *
     * @return void
     */
    public function testWebhook()
    {
        $connector = new FakeConnector();
        $connection = new ConnectorConnection('c1', [], ['webhookSecret' => 'hook']);
        $body = '{"id":"item-1"}';
        $request = new WebhookRequest([
            'x-fake-signature' => [FakeConnector::sign($body, 'hook')],
            'X-Fake-Delivery' => 'd-1',
            'X-FAKE-EVENT' => 'item.created',
        ], $body);

        $this->assertSame('d-1', $request->header('x-fake-delivery'));
        $this->assertTrue($connector->verifyWebhook($request, $connection));
        $this->assertFalse($connector->verifyWebhook($request, new ConnectorConnection('c1', [], ['webhookSecret' => 'other'])));
        $this->assertFalse($connector->verifyWebhook($request, new ConnectorConnection('c1')));
        $this->assertFalse($connector->verifyWebhook(new WebhookRequest(['X-Fake-Signature' => FakeConnector::sign($body, 'hook')], $body . ' '), $connection));

        $event = $connector->parseWebhook($request, $connection);
        $this->assertSame('d-1', $event->deliveryId());
        $this->assertSame('item.created', $event->eventType());
        $this->assertSame(['id' => 'item-1'], $event->payload());
    }

    /**
     * A delivery the connector cannot read is a non-retryable error; an event needs a delivery id and type.
     *
     * @return void
     */
    public function testUnreadableWebhook()
    {
        try {
            (new FakeConnector())->parseWebhook(new WebhookRequest(['X-Fake-Event' => 'item.created'], 'not json'), new ConnectorConnection('c1'));
            $this->fail('Parsed an unreadable delivery');
        } catch (ConnectorError $error) {
            $this->assertSame('non_retryable', $error->errorClass());
        }

        $this->expectException(\InvalidArgumentException::class);
        new WebhookEvent('', 'item.created', []);
    }

    /**
     * Connectors are gateways to external systems: the contract and the connectors never use Gaia models or the
     * database (PP-008, 3.1).
     *
     * @return void
     */
    public function testConnectorsNeverTouchGaiaModels()
    {
        $files = array_merge(
            glob(APP_PATH . '/core/libs/integrations/*.php'),
            glob(APP_PATH . '/core/libs/integrations/connectors/*.php') ?: [],
            [__DIR__ . '/FakeConnector.php', __DIR__ . '/FakeConnectorV2.php']
        );
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            foreach (['Gaia\\MVC\\Models', 'Gaia\\Core\\MVC\\Models', 'Phalcon\\Mvc\\Model', 'Phalcon\\Db', "getDI()", "->get('db')"] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, basename($file) . " uses {$forbidden}");
            }
        }
    }
}
