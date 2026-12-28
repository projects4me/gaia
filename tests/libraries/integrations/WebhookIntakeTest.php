<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectionDocumentMasker;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\HookSecret;
use Gaia\Libraries\Integrations\HookUrl;
use Gaia\Libraries\Integrations\IntegrationLog;
use Gaia\Libraries\Integrations\IssuedHookSecrets;
use Gaia\Libraries\Integrations\Webhooks\WebhookInbox;
use Gaia\Libraries\Integrations\Webhooks\WebhookIntake;
use Gaia\Libraries\Integrations\Webhooks\WebhookIntakeResult;
use Gaia\Libraries\Integrations\Webhooks\WebhookRefused;
use Gaia\Libraries\Integrations\Webhooks\WebhookTarget;
use Gaia\Libraries\Integrations\Webhooks\WebhookTargets;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Integrations\Webhooks\WebhookUnreadable;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Runtime\DispatcherWake;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests WebhookIntake (Integrations D-007) with the fake connector, a stubbed connection lookup and an inbox on a
 * mocked database, so nothing is read or written. Also the hook secret, the hook URL, the webhook body limit and the
 * masking of the stored hash.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookIntakeTest extends TestCase
{
    private const WEBHOOK_SECRET = 'fake-webhook-secret';
    private const HOOK_SECRET = 'hook-secret';

    /**
     * @var array[] The parameters of each inbox insert
     */
    private array $inserts = [];

    /**
     * @var bool[] The stored rows' connection and delivery ids, as keys
     */
    private array $storedKeys = [];

    /**
     * @var int How often the inbox woke the dispatcher
     */
    private int $wakes = 0;

    /**
     * @var \ArrayObject The messages the intake logged
     */
    private \ArrayObject $logged;

    protected function setUp(): void
    {
        $this->logged = new \ArrayObject();
    }

    private function targets(?array $connection): WebhookTargets
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        if ($connection !== null && isset($connection['credentials']) && is_array($connection['credentials'])) {
            $connection['credentials'] = json_encode(array_map([$cipher, 'encrypt'], $connection['credentials']));
        }
        $registry = ConnectorRegistry::fromFile(__DIR__ . '/fixtures/integrations.php');

        return new class ($registry, new ConnectionCredentials($cipher), $connection) extends WebhookTargets {
            private ?array $connection;

            public function __construct($registry, $credentials, ?array $connection)
            {
                parent::__construct($registry, $credentials);
                $this->connection = $connection;
            }

            protected function findConnection(string $connectionId): ?array
            {
                return $this->connection !== null && $this->connection['id'] === $connectionId ? $this->connection : null;
            }
        };
    }

    private function target(array $over = []): WebhookTarget
    {
        return $this->targets($this->connection($over))->target('c1', self::HOOK_SECRET);
    }

    private function intake(bool $duplicate = false, ?IntegrationLog $telemetry = null): WebhookIntake
    {
        $db = $this->createMock(AdapterInterface::class);
        // Like the unique index on (connectionId, deliveryId): a delivery id the connection has is not stored again.
        $db->method('fetchOne')->willReturnCallback(function ($sql, $mode, $params) use ($duplicate) {
            $this->inserts[] = $params;
            $key = $params[1] . '|' . $params[3];
            if ($duplicate || isset($this->storedKeys[$key])) {
                return [];
            }
            $this->storedKeys[$key] = true;
            return ['id' => $params[0]];
        });
        $wake = $this->createMock(DispatcherWake::class);
        $wake->method('notify')->willReturnCallback(function () {
            $this->wakes++;
        });
        $registry = ConnectorRegistry::fromFile(__DIR__ . '/fixtures/integrations.php');

        return new class ($registry, new WebhookInbox($db, $wake), $this->logged, $telemetry) extends WebhookIntake {
            private \ArrayObject $logged;

            public function __construct($registry, $inbox, \ArrayObject $logged, $telemetry)
            {
                parent::__construct($registry, $inbox, $telemetry);
                $this->logged = $logged;
            }

            protected function log(string $message, array $context): void
            {
                $this->logged[] = $message;
            }
        };
    }

    private function connection(array $over = []): array
    {
        return $over + [
            'id' => 'c1',
            'workspaceId' => 'w1',
            'connectorKey' => FakeConnector::KEY,
            'connectorVersion' => FakeConnector::VERSION,
            'status' => 'active',
            'hookSecret' => HookSecret::hash(self::HOOK_SECRET),
            'config' => '{"baseUrl":"https://fake.example.com"}',
            'credentials' => ['token' => FakeConnector::VALID_TOKEN, 'webhookSecret' => self::WEBHOOK_SECRET],
        ];
    }

    private function delivery(string $type = 'item.created', string $delivery = 'd-1', ?string $signature = null, string $body = '{"id":"item-1"}'): WebhookRequest
    {
        return new WebhookRequest([
            'X-Fake-Signature' => $signature ?? FakeConnector::sign($body, self::WEBHOOK_SECRET),
            'X-Fake-Delivery' => $delivery,
            'X-Fake-Event' => $type,
        ], $body);
    }

    /**
     * The target with the batching fake connector (Integrations D-019) on the same connection.
     */
    private function batchTarget(): WebhookTarget
    {
        $target = $this->target();

        return new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, new BatchingFakeConnector(), $target->connection());
    }

    /**
     * A signed batch delivery of the given events.
     */
    /**
     * A result's stored, duplicate and ignored counts.
     */
    private function counts(WebhookIntakeResult $result): array
    {
        return [$result->stored(), $result->duplicate(), $result->ignored()];
    }

    private function batch(array $events): WebhookRequest
    {
        $body = (string) json_encode(['events' => $events]);

        return new WebhookRequest(['X-Fake-Signature' => FakeConnector::sign($body, self::WEBHOOK_SECRET)], $body);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (WebhookRefused $e) {
            return $e->reason();
        }
        $this->fail('The delivery was not refused.');
    }

    public function testADeclaredEventIsStoredForTheConnection()
    {
        $intake = $this->intake();

        $result = $intake->accept($this->target(), $this->delivery());

        $this->assertSame(WebhookIntake::STORED, $result->status());
        $this->assertSame([1, 0, 0], $this->counts($result));
        $this->assertSame(1, $this->wakes);
        $this->assertCount(1, $this->inserts);
        [, $connectionId, $workspaceId, $deliveryId, $eventType, $payload, $remoteType, $remoteId, $inboxStatus] = $this->inserts[0];
        $this->assertSame(['c1', 'w1', 'd-1', 'item.created', '{"id":"item-1"}', WebhookInbox::RECEIVED], [$connectionId, $workspaceId, $deliveryId, $eventType, $payload, $inboxStatus]);
        // The fake connector names the record the event is about; the inbox keeps it (Integrations D-015).
        $this->assertSame(['fake.record', 'item-1'], [$remoteType, $remoteId]);
    }

    public function testARedeliveryIsADuplicate()
    {
        $intake = $this->intake(true);

        $this->assertSame(WebhookIntake::DUPLICATE, $intake->accept($this->target(), $this->delivery())->status());
        $this->assertSame(0, $this->wakes, 'nothing stored, nothing to wake the dispatcher for');
    }

    public function testAnUndeclaredEventTypeIsDroppedWithoutAWrite()
    {
        $intake = $this->intake();

        $this->assertSame(WebhookIntake::IGNORED, $intake->accept($this->target(), $this->delivery('item.renamed'))->status());
        $this->assertSame([], $this->inserts);
    }

    public function testEachEventOfABatchIsStoredOnItsOwnRowAndCounted()
    {
        $intake = $this->intake();
        $target = $this->batchTarget();
        $events = [
            ['type' => 'item.created', 'id' => 'item-1'],
            ['type' => 'item.created', 'id' => 'item-1'],
            ['type' => 'item.renamed', 'id' => 'item-2'],
        ];

        $result = $intake->accept($target, $this->batch($events));

        // The second event is the first one again (same JSON, same delivery id) and the third is not declared.
        $this->assertSame([1, 1, 1], $this->counts($result), 'stored, duplicate, ignored');
        $this->assertNull($result->status(), 'a batch has counts and no status');
        $this->assertCount(2, $this->inserts, 'the undeclared event is never written');
        [, $connectionId, $workspaceId, $deliveryId, $eventType, $payload, $remoteType, $remoteId] = $this->inserts[0];
        $this->assertSame(['c1', 'w1', hash('sha256', '{"type":"item.created","id":"item-1"}'), 'item.created', '{"type":"item.created","id":"item-1"}'], [$connectionId, $workspaceId, $deliveryId, $eventType, $payload]);
        $this->assertSame(['fake.record', 'item-1'], [$remoteType, $remoteId], 'each event names its own remote record');
        $this->assertSame(1, $this->wakes, 'one wake for the whole batch');

        $again = $intake->accept($target, $this->batch($events));

        $this->assertSame([0, 2, 1], $this->counts($again), 'a redelivered batch stores nothing');
        $this->assertSame(1, $this->wakes);
    }

    public function testEachEventOfABatchWritesItsOwnWebhookLineInOrder()
    {
        $lines = new \ArrayObject();
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function ($message, $context) use ($lines) {
            $lines[] = [$context['event_type'] ?? null, $context['result']];
        });
        $intake = $this->intake(false, new IntegrationLog($logger));

        $intake->accept($this->batchTarget(), $this->batch([
            ['type' => 'item.renamed'],
            ['type' => 'item.created', 'id' => 'item-1'],
            ['type' => 'item.deleted', 'id' => 'item-1'],
        ]));

        $this->assertSame([['item.renamed', 'dropped'], ['item.created', 'verified'], ['item.deleted', 'verified']], $lines->getArrayCopy());
    }

    public function testAnEmptyBatchIsAcceptedWithNothingStored()
    {
        $intake = $this->intake();

        $result = $intake->accept($this->batchTarget(), $this->batch([]));

        $this->assertSame([0, 0, 0], $this->counts($result));
        $this->assertSame([], $this->inserts);
        $this->assertSame(0, $this->wakes);
    }

    public function testABatchWithAnUnreadableEventStoresNothing()
    {
        $intake = $this->intake();
        $target = $this->batchTarget();
        $tooLong = new class extends BatchingFakeConnector {
            public function parseWebhookBatch(WebhookRequest $request, ConnectorConnection $connection): array
            {
                return [new WebhookEvent('d-1', 'item.created', []), new WebhookEvent(str_repeat('d', 256), 'item.created', [])];
            }
        };
        $notAnEvent = new class extends BatchingFakeConnector {
            public function parseWebhookBatch(WebhookRequest $request, ConnectorConnection $connection): array
            {
                return [new WebhookEvent('d-1', 'item.created', []), ['deliveryId' => 'd-2']];
            }
        };
        $tooMany = array_fill(0, WebhookIntake::MAX_BATCH_EVENTS + 1, ['type' => 'item.created']);
        $cases = [
            [$target, $this->batch([['type' => 'item.created'], ['id' => 'no-type']])],
            [$target, $this->batch(array_map(fn($i) => ['type' => 'item.created', 'id' => 'item-' . $i], array_keys($tooMany)))],
            [new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, $tooLong, $target->connection()), $this->batch([])],
            [new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, $notAnEvent, $target->connection()), $this->batch([])],
        ];

        foreach ($cases as [$caseTarget, $request]) {
            try {
                $intake->accept($caseTarget, $request);
                $this->fail('A batch with an unreadable event was accepted.');
            } catch (WebhookUnreadable $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->inserts, 'no event of an unreadable batch is stored');
        $this->assertContains('webhook batch holds something other than an event', $this->logged->getArrayCopy());
    }

    public function testAnInsertFailingPartWayStillWakesTheDispatcherForTheRowsBeforeIt()
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(['id' => 'row-1'], $this->throwException(new \RuntimeException('db down')));
        $wake = $this->createMock(DispatcherWake::class);
        $wake->expects($this->once())->method('notify');
        $inbox = new WebhookInbox($db, $wake);

        $this->expectException(\RuntimeException::class);
        $inbox->recordEach('c1', 'w1', [new WebhookEvent('d-1', 'item.created', []), new WebhookEvent('d-2', 'item.created', [])]);
    }

    public function testEachDeliveryWritesOneWebhookLineWithItsResult()
    {
        $lines = new \ArrayObject();
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function ($message, $context) use ($lines) {
            $lines[] = [$message, $context];
        });
        $intake = $this->intake(false, new IntegrationLog($logger));
        $target = $this->target();

        $intake->accept($target, $this->delivery());
        $intake->accept($target, $this->delivery('item.renamed'));
        $this->refusal(fn() => $intake->accept($target, $this->delivery('item.created', 'd-1', 'sha256=forged')));

        $this->assertSame([
            ['integration.webhook', ['event' => 'integration.webhook', 'connector' => FakeConnector::KEY, 'connection_id' => 'c1', 'event_type' => 'item.created', 'result' => 'verified']],
            ['integration.webhook', ['event' => 'integration.webhook', 'connector' => FakeConnector::KEY, 'connection_id' => 'c1', 'event_type' => 'item.renamed', 'result' => 'dropped']],
            ['integration.webhook', ['event' => 'integration.webhook', 'connector' => FakeConnector::KEY, 'connection_id' => 'c1', 'result' => 'rejected']],
        ], $lines->getArrayCopy());
        $this->assertStringNotContainsString(self::WEBHOOK_SECRET, json_encode($lines->getArrayCopy()));
        $this->assertStringNotContainsString('forged', json_encode($lines->getArrayCopy()));
    }

    public function testTheTargetIsRefusedForEachReason()
    {
        $this->assertSame(WebhookRefused::UNKNOWN_CONNECTION, $this->refusal(fn() => $this->targets($this->connection())->target('other', self::HOOK_SECRET)));
        $this->assertSame(WebhookRefused::UNKNOWN_CONNECTION, $this->refusal(fn() => $this->targets(null)->target('', self::HOOK_SECRET)));
        $this->assertSame(WebhookRefused::WRONG_SECRET, $this->refusal(fn() => $this->targets($this->connection())->target('c1', 'guess')));
        $this->assertSame(WebhookRefused::WRONG_SECRET, $this->refusal(fn() => $this->targets($this->connection())->target('c1', '')));
        $this->assertSame(WebhookRefused::WRONG_SECRET, $this->refusal(fn() => $this->targets($this->connection(['hookSecret' => null]))->target('c1', self::HOOK_SECRET)));
        $this->assertSame(WebhookRefused::INACTIVE_CONNECTION, $this->refusal(fn() => $this->targets($this->connection(['status' => 'paused']))->target('c1', self::HOOK_SECRET)));
        $this->assertSame(WebhookRefused::UNKNOWN_CONNECTOR, $this->refusal(fn() => $this->targets($this->connection(['connectorVersion' => '9']))->target('c1', self::HOOK_SECRET)));
    }

    public function testABadSignatureIsRefusedWithoutAWrite()
    {
        $intake = $this->intake();
        $target = $this->target();

        $this->assertSame(WebhookRefused::BAD_SIGNATURE, $this->refusal(fn() => $intake->accept($target, $this->delivery('item.created', 'd-1', 'sha256=forged'))));
        $this->assertSame([], $this->inserts);
    }

    public function testAConnectorThatThrowsWhileVerifyingRefusesTheDelivery()
    {
        $connector = new class extends FakeConnector {
            public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
            {
                throw new \InvalidArgumentException('The signature header is malformed.');
            }
        };
        $target = new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, $connector, new ConnectorConnection('c1'));

        $this->assertSame(WebhookRefused::BAD_SIGNATURE, $this->refusal(fn() => $this->intake()->accept($target, $this->delivery())));
        $this->assertSame([], $this->inserts);
    }

    public function testAConnectorBugWhileVerifyingIsRefusedAndLogged()
    {
        $connector = new class extends FakeConnector {
            public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
            {
                return $this->brokenVerdict();
            }

            /**
             * @return mixed An array, which the bool return type turns into a TypeError
             */
            private function brokenVerdict()
            {
                return [];
            }
        };
        $target = new WebhookTarget('w1', FakeConnector::KEY, FakeConnector::VERSION, $connector, new ConnectorConnection('c1'));

        $this->assertSame(WebhookRefused::BAD_SIGNATURE, $this->refusal(fn() => $this->intake()->accept($target, $this->delivery())));
        $this->assertSame(['webhook verification failed in the connector'], $this->logged->getArrayCopy());
        $this->assertSame([], $this->inserts);
    }

    public function testAVerifiedDeliveryItsConnectorCannotReadIsUnreadable()
    {
        $intake = $this->intake();
        $target = $this->target();

        foreach ([$this->delivery('item.created', 'd-1', null, 'not json'), $this->delivery('item.created', str_repeat('d', 256))] as $request) {
            try {
                $intake->accept($target, $request);
                $this->fail('An unreadable delivery was accepted.');
            } catch (WebhookUnreadable $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->inserts);
    }

    public function testTheTargetCarriesTheConnectorBodyLimit()
    {
        $this->assertSame(ConnectorLimits::DEFAULT_MAX_WEBHOOK_BYTES, $this->target()->maxBodyBytes());
        $this->assertSame(512, (new ConnectorLimits(3, 15, 1, [], 512))->maxWebhookBytes());
        $this->expectException(\InvalidArgumentException::class);
        new ConnectorLimits(3, 15, 1, [], 0);
    }

    public function testAHookSecretIsHandedOutOnceAndMatchedByItsHash()
    {
        $issued = new IssuedHookSecrets();
        $hash = $issued->issue('c9');
        $secret = $issued->take('c9');

        $this->assertSame(48, strlen((string) $secret));
        $this->assertSame(HookSecret::hash((string) $secret), $hash);
        $this->assertNull($issued->take('c9'));
        $this->assertNull((new IssuedHookSecrets())->take('c9'), 'another request holds no secret from this one');
        $this->assertTrue(HookSecret::matches($secret, $hash));
        $this->assertFalse(HookSecret::matches('other', $hash));
        $this->assertFalse(HookSecret::matches(null, $hash));
        $this->assertFalse(HookSecret::matches($secret, null));
    }

    public function testTheHookUrlCarriesTheConnectionAndSecretInItsQuery()
    {
        $this->assertSame(
            '/api/v1/integrationhook?connection=c%201&secret=s%26t',
            HookUrl::build('c 1', 's&t')
        );
    }

    public function testTheStoredHookSecretHashIsNeverReturned()
    {
        $document = ConnectionDocumentMasker::maskDocument(['data' => [
            'type' => 'integrationconnection', 'id' => 'c1', 'attributes' => ['hookSecret' => 'hash', 'credentials' => '{}'],
        ]]);

        $this->assertArrayNotHasKey('hookSecret', $document['data']['attributes']);
    }

    public function testCredentialsSealedWithAnotherKeyRefuseTheDelivery()
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $other = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $connection = $this->connection(['credentials' => json_encode(['webhookSecret' => $other->encrypt(self::WEBHOOK_SECRET)])]);

        $this->assertSame(WebhookRefused::UNREADABLE_CREDENTIALS, $this->refusal(fn() => $this->targets($connection)->target('c1', self::HOOK_SECRET)));
    }
}
