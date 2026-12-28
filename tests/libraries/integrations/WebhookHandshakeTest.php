<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\IntegrationLog;
use Gaia\Libraries\Integrations\RegisteredWebhook;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Integrations\Webhooks\CallbackUrl;
use Gaia\Libraries\Integrations\Webhooks\WebhookHandshakes;
use Gaia\Libraries\Integrations\Webhooks\WebhookRefused;
use Gaia\Libraries\Integrations\Webhooks\WebhookRegistrations;
use Gaia\Libraries\Integrations\Webhooks\WebhookTarget;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Webhook handshakes (Integrations D-018): HandshakeReply's checks, the request's method, the context a connector gets,
 * the marker in the registered URL, WebhookHandshakes with the fake handshake connector and the endpoint's reads and
 * write in WebhookRegistrations.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookHandshakeTest extends TestCase
{
    private const URL = 'https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=abc123';

    /**
     * @var array[] What WebhookHandshakes stored: [connectionId, webhookId, secret]
     */
    private array $stored = [];

    /**
     * @var string[] The integration.webhook results logged
     */
    private array $results = [];

    private SettingsCipher $cipher;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $this->cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    }

    public function testAReplyTakesOnlyA2xxStatusOneLineHeadersAndABoundedBodyAndSecret()
    {
        $reply = new HandshakeReply(200, ['X-Hook-Secret' => 's3'], '', 's3');
        $this->assertSame(['X-Hook-Secret' => 's3'], $reply->headers());
        $this->assertSame('s3', $reply->secret());
        $this->assertStringNotContainsString('s3', print_r($reply, true));

        $bad = [
            'status 302' => fn() => new HandshakeReply(302),
            'split header' => fn() => new HandshakeReply(200, ['X-A' => "v\r\nSet-Cookie: x"]),
            'header name' => fn() => new HandshakeReply(200, ['X A' => 'v']),
            'large body' => fn() => new HandshakeReply(200, [], str_repeat('a', HandshakeReply::MAX_BODY + 1)),
            'empty secret' => fn() => new HandshakeReply(200, [], '', ''),
        ];
        foreach ($bad as $name => $build) {
            try {
                $build();
                $this->fail($name . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testARequestKeepsItsMethodUpperCasedAndDefaultsToPost()
    {
        $this->assertSame('POST', (new WebhookRequest([], ''))->method());
        $this->assertSame('HEAD', (new WebhookRequest([], '', 'head'))->method());
    }

    public function testTheContextNamesTheActiveRegistrationTheRequestIsFor()
    {
        $one = new RegisteredWebhook('h1', 'board-1', self::URL . '&webhook=h1', 'hs');
        $two = new RegisteredWebhook('h2', 'board-2', self::URL . '&webhook=h2');
        $context = new WebhookContext(new ConnectorConnection('c1'), [$one, $two], 'h2');

        $this->assertSame([$one, $two], $context->registrations());
        $this->assertSame($two, $context->registration());
        $this->assertNull((new WebhookContext(new ConnectorConnection('c1'), [$one], 'h9'))->registration());
        $this->assertNull((new WebhookContext(new ConnectorConnection('c1'), [$one], ''))->webhookId());
        $this->assertStringNotContainsString('abc123', print_r($one, true));
        $this->assertStringNotContainsString("'hs'", var_export($one->__debugInfo(), true));
    }

    public function testTheRegisteredUrlNamesTheWebhookAndKeepsItsSecretMaskable()
    {
        $url = CallbackUrl::forWebhook(self::URL, 'h-1');

        $this->assertSame(self::URL . '&webhook=h-1', $url);
        $this->assertSame('https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=***&webhook=h-1', CallbackUrl::mask($url));
    }

    public function testAConnectorWithoutHandshakesLeavesEveryRequestToTheIntake()
    {
        $target = $this->target(new FakeConnector());

        $this->assertNull($this->handshakes()->answer($target, new WebhookRequest(['X-Hook-Secret' => 's'], ''), $this->context('h1')));
        $this->assertSame([], $this->stored);
    }

    public function testAChallengeIsEchoedAndNothingIsStored()
    {
        $reply = $this->handshakes()->answer(
            $this->target(new HandshakingFakeConnector()),
            new WebhookRequest([], '{"challenge":"ch-42"}'),
            $this->context('')
        );

        $this->assertSame(200, $reply->status());
        $this->assertSame('{"challenge":"ch-42"}', $reply->body());
        $this->assertSame([], $this->stored);
        $this->assertSame([IntegrationLog::HANDSHAKE], $this->results);
    }

    public function testAHookSecretIsEchoedAndStoredOnThePendingWebhookTheRequestNames()
    {
        $reply = $this->handshakes()->answer(
            $this->target(new HandshakingFakeConnector()),
            new WebhookRequest(['X-Hook-Secret' => 'hook-secret-1'], ''),
            $this->context('h1')
        );

        $this->assertSame(['X-Hook-Secret' => 'hook-secret-1'], $reply->headers());
        $this->assertSame([['c1', 'h1', 'hook-secret-1']], $this->stored);
    }

    public function testAHookSecretWithoutAPendingWebhookIsRefused()
    {
        $handshakes = $this->handshakes(false);

        $this->assertSame(WebhookRefused::NO_PENDING_WEBHOOK, $this->refusal(fn() => $handshakes->answer(
            $this->target(new HandshakingFakeConnector()),
            new WebhookRequest(['X-Hook-Secret' => 'hook-secret-1'], ''),
            $this->context('h1')
        )));
        $this->assertSame([IntegrationLog::REJECTED], $this->results);
    }

    public function testAHookSecretThatCannotBeStoredIsLoggedAsRejected()
    {
        $registrations = $this->createMock(WebhookRegistrations::class);
        $registrations->method('storeHandshakeSecret')->willThrowException(new \RuntimeException('No settings key'));
        $log = $this->createMock(IntegrationLog::class);
        $log->method('webhook')->willReturnCallback(function ($connector, $connectionId, $eventType, $result) {
            $this->results[] = $result;
        });

        try {
            (new WebhookHandshakes($registrations, $log))->answer(
                $this->target(new HandshakingFakeConnector()),
                new WebhookRequest(['X-Hook-Secret' => 'hook-secret-1'], ''),
                $this->context('h1')
            );
            $this->fail('The store failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No settings key', $e->getMessage());
        }
        $this->assertSame([IntegrationLog::REJECTED], $this->results);
    }

    public function testAHandshakeTheConnectorCannotAnswerIsRefused()
    {
        $this->assertSame(WebhookRefused::BAD_HANDSHAKE, $this->refusal(fn() => $this->handshakes()->answer(
            $this->target(new HandshakingFakeConnector()),
            new WebhookRequest([], '{"challenge":["not","text"]}'),
            $this->context('')
        )));
        $this->assertSame([], $this->stored);
    }

    public function testADeliveryIsNotAHandshake()
    {
        $this->assertNull($this->handshakes()->answer(
            $this->target(new HandshakingFakeConnector()),
            new WebhookRequest(['X-Fake-Event' => 'item.created'], '{"id":"item-1"}'),
            $this->context('')
        ));
    }

    public function testTheContextHoldsTheActiveRegistrationsWithTheirRegisteredUrlAndDecryptedSecret()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->once())->method('fetchAll')
            ->with($this->stringContains('FROM integration_webhooks'), $this->anything(), ['c1', 'active'])
            ->willReturn([
                ['id' => 'h1', 'scope' => 'board-1', 'callbackUrl' => self::URL, 'handshakeSecret' => $this->cipher->encrypt('hs-1')],
                ['id' => 'h2', 'scope' => 'board-2', 'callbackUrl' => self::URL, 'handshakeSecret' => 'sbx1:unreadable'],
            ]);

        $context = (new WebhookRegistrations($db, $this->cipher))->context($this->target(new FakeConnector()), 'h1');

        $this->assertSame('c1', $context->connection()->id());
        $this->assertSame(self::URL . '&webhook=h1', $context->registration()->callbackUrl());
        $this->assertSame('hs-1', $context->registration()->handshakeSecret());
        $this->assertNull($context->registrations()[1]->handshakeSecret(), 'a secret that cannot be read counts as none');
    }

    public function testTheHandshakeSecretIsStoredEncryptedOnlyOnAPendingRowOfTheConnection()
    {
        $db = $this->createMock(AdapterInterface::class);
        $written = [];
        $db->method('execute')->willReturnCallback(function (string $sql, array $values) use (&$written) {
            $written = [$sql, $values];
            return true;
        });
        $db->method('affectedRows')->willReturnOnConsecutiveCalls(1, 0);
        $registrations = new WebhookRegistrations($db, $this->cipher);

        $this->assertTrue($registrations->storeHandshakeSecret('c1', 'h1', 'hs-1'));
        [$sql, $values] = $written;
        $this->assertStringContainsString('WHERE id = ? AND "connectionId" = ? AND status = ? AND deleted = false', $sql);
        $this->assertSame(['h1', 'c1', 'pending'], array_slice($values, 2));
        $this->assertTrue(SettingsCipher::isEncrypted($values[0]));
        $this->assertSame('hs-1', $this->cipher->decrypt($values[0]));

        $this->assertFalse($registrations->storeHandshakeSecret('c1', 'h1', 'hs-1'), 'no pending row');
    }

    public function testAHandshakeNamingNoWebhookWritesNothing()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->never())->method('execute');

        $this->assertFalse((new WebhookRegistrations($db, $this->cipher))->storeHandshakeSecret('c1', '', 'hs-1'));
    }

    private function handshakes(bool $pending = true): WebhookHandshakes
    {
        $registrations = $this->createMock(WebhookRegistrations::class);
        $registrations->method('storeHandshakeSecret')->willReturnCallback(function (...$arguments) use ($pending) {
            $this->stored[] = $arguments;
            return $pending;
        });
        $log = $this->createMock(IntegrationLog::class);
        $log->method('webhook')->willReturnCallback(function ($connector, $connectionId, $eventType, $result) {
            $this->results[] = $result;
        });

        return new WebhookHandshakes($registrations, $log);
    }

    private function target($connector): WebhookTarget
    {
        return new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, $connector, new ConnectorConnection('c1'));
    }

    private function context(string $webhookId): WebhookContext
    {
        return new WebhookContext(new ConnectorConnection('c1'), [], $webhookId);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (WebhookRefused $e) {
            return $e->reason();
        }
        $this->fail('The request was not refused.');
    }
}
