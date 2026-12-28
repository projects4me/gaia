<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Workflows\SideEffectClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ConnectorRegistry: resolving a connector by key and version and its descriptors, unknown keys,
 * versions and operations, and refusing a misregistered connector.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorRegistryTest extends TestCase
{
    /**
     * @var OperationDescriptor|null The operation LinkedConnector declares on top of the fake's
     */
    public static $linked;
    private const FIXTURE = __DIR__ . '/fixtures/integrations.php';

    /**
     * A key and version resolve to their connector, built once.
     *
     * @return void
     */
    public function testResolvesAConnectorByKeyAndVersion()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);

        $connector = $registry->get('fake', '1');

        $this->assertInstanceOf(FakeConnector::class, $connector);
        $this->assertNotInstanceOf(FakeConnectorV2::class, $connector);
        $this->assertSame('1', $connector->describe()->version());
        $this->assertSame($connector, $registry->get('fake', '1'));
    }

    /**
     * Without a version the newest registered version resolves, whatever the file's order.
     *
     * @return void
     */
    public function testResolvesTheNewestVersionWithoutOne()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);

        $this->assertSame(['fake'], $registry->keys());
        $this->assertSame(['1', '2'], $registry->versions('fake'));
        $this->assertInstanceOf(FakeConnectorV2::class, $registry->get('fake'));
    }

    /**
     * The registry resolves a connector version's operation and trigger descriptors.
     *
     * @return void
     */
    public function testResolvesDescriptors()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);

        $create = $registry->operation('fake', '1', 'create_item');
        $this->assertSame(SideEffectClass::EXTERNAL_WRITE, $create->sideEffect());
        $this->assertTrue($create->isIdempotent());
        $this->assertTrue($create->declaresOutcome('already_exists'));
        $this->assertSame(['name'], $create->inputSchema()['required']);
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $registry->operation('fake', '1', 'get_item')->sideEffect());
        $this->assertSame('delete_item', $registry->operation('fake', '2', 'delete_item')->name());

        $this->assertSame('item.created', $registry->trigger('fake', '1', 'item.created')->eventType());
        $this->assertNull($registry->trigger('fake', '1', 'item.renamed'));
    }

    /**
     * An unknown key is an error, and so is checking its versions.
     *
     * @return void
     */
    public function testUnknownKeyIsAnError()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);
        $this->assertFalse($registry->has('jira'));

        $this->expectException(ConnectorNotFound::class);
        $this->expectExceptionMessage('Unknown connector jira.');
        $registry->get('jira');
    }

    /**
     * An unregistered version of a known connector is an error naming the registered ones.
     *
     * @return void
     */
    public function testUnknownVersionIsAnError()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);
        $this->assertTrue($registry->has('fake', '2'));
        $this->assertFalse($registry->has('fake', '3'));

        $this->expectException(ConnectorNotFound::class);
        $this->expectExceptionMessage('Connector fake has no version 3; registered: 1, 2.');
        $registry->get('fake', '3');
    }

    /**
     * An operation the connector version does not declare is an error: version 1 has no delete_item.
     *
     * @return void
     */
    public function testUnknownOperationIsAnError()
    {
        $registry = ConnectorRegistry::fromFile(self::FIXTURE);

        $this->expectException(ConnectorNotFound::class);
        $this->expectExceptionMessage('Connector fake 1 has no operation delete_item.');
        $registry->operation('fake', '1', 'delete_item');
    }

    /**
     * A class registered under a key or version it does not describe itself with is refused.
     *
     * @return void
     */
    public function testRefusesAConnectorRegisteredUnderAnotherVersion()
    {
        $registry = new ConnectorRegistry(['fake' => ['3' => FakeConnector::class]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('describes itself as fake@1, but is registered as fake@3');
        $registry->get('fake', '3');
    }

    /**
     * A registered class that is not a Connector is refused.
     *
     * @return void
     */
    public function testRefusesAClassThatIsNotAConnector()
    {
        $registry = new ConnectorRegistry(['fake' => ['1' => \stdClass::class]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which is not a Connector class');
        $registry->get('fake');
    }

    /**
     * A connector that cannot be built without arguments is refused with a LogicException, on every attempt.
     *
     * @return void
     */
    public function testRefusesAConnectorThatNeedsConstructorArguments()
    {
        $connector = new class ('x') extends FakeConnector {
            public function __construct(string $required)
            {
            }
        };
        $registry = new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);

        foreach ([1, 2] as $attempt) {
            try {
                $registry->get('fake');
                $this->fail("Attempt {$attempt} built the connector.");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('cannot be built without arguments', $e->getMessage());
            }
        }
    }

    /**
     * A connector that declares an operation twice is refused.
     *
     * @return void
     */
    public function testRefusesAnOperationDeclaredTwice()
    {
        $connector = new class extends FakeConnector {
            public function operations(): array
            {
                $operations = parent::operations();

                return array_merge($operations, [$operations[0]]);
            }
        };
        $registry = new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must declare each operation once');
        $registry->get('fake');
    }

    /**
     * A connector that declares a trigger twice is refused.
     *
     * @return void
     */
    public function testRefusesATriggerDeclaredTwice()
    {
        $connector = new class extends FakeConnector {
            public function triggers(): array
            {
                $triggers = parent::triggers();

                return array_merge($triggers, [$triggers[0]]);
            }
        };
        $registry = new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must declare each trigger once');
        $registry->get('fake');
    }

    /**
     * Two versions that compare equal ("1.0" and "1-0") are refused, since neither would be the newest.
     *
     * @return void
     */
    public function testRefusesEqualVersions()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lists version 1-0 twice');
        new ConnectorRegistry(['fake' => ['1.0' => FakeConnector::class, '1-0' => FakeConnectorV2::class]]);
    }

    /**
     * A malformed registry entry is refused when the registry is built.
     *
     * @return void
     */
    public function testRefusesAnEntryWithoutVersions()
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConnectorRegistry(['fake' => FakeConnector::class]);
    }

    /**
     * The app's registry file loads; it registers no connector yet.
     *
     * @return void
     */
    public function testTheAppRegistryLoads()
    {
        $registry = ConnectorRegistry::fromFile();

        foreach ($registry->keys() as $key) {
            foreach ($registry->versions($key) as $version) {
                $this->assertSame($key, $registry->get($key, $version)->describe()->key());
            }
        }
        $this->assertIsArray($registry->keys());
    }

    /**
     * A creates operation declares already_linked on top of its own outcomes; a targets one keeps its own (D-014).
     *
     * @return void
     */
    public function testResolvesLinkRoles()
    {
        $registry = new ConnectorRegistry(['fake' => ['1' => FakeConnector::class]]);

        $create = $registry->operation('fake', '1', 'create_record');
        $this->assertSame([OperationLink::CREATES, FakeConnector::RECORD], [$create->link()->role(), $create->link()->remoteType()]);
        $this->assertSame([OperationLink::ALREADY_LINKED], $create->businessOutcomes());
        $this->assertTrue($registry->operation('fake', '1', 'update_record')->link()->isTargets());
        $this->assertSame([OperationLink::NOT_LINKED], $registry->operation('fake', '1', 'comment_record')->businessOutcomes());
        $this->assertNull($registry->operation('fake', '1', 'create_item')->link());
    }

    /**
     * A malformed link declaration is refused when the connector is resolved (D-014).
     *
     * @dataProvider malformedLinks
     * @param OperationDescriptor $operation
     * @param string $message
     * @return void
     */
    public function testRefusesAMalformedLinkDeclaration(OperationDescriptor $operation, string $message)
    {
        self::$linked = $operation;
        $connector = new class extends FakeConnector {
            public function operations(): array
            {
                return array_merge(parent::operations(), [ConnectorRegistryTest::$linked]);
            }
        };
        $registry = new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $registry->get('fake');
    }

    /**
     * @return array[]
     */
    public static function malformedLinks(): array
    {
        $record = ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']]];
        $plain = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]];
        $creates = OperationLink::creates('fake.record');
        $targets = OperationLink::targets('fake.record');

        return [
            'a create that only reads' => [
                new OperationDescriptor('make', $plain, $record, SideEffectClass::EXTERNAL_READ, [], false, null, $creates),
                'must be external_write',
            ],
            'a create without a remoteId output' => [
                new OperationDescriptor('make', $plain, $plain, SideEffectClass::EXTERNAL_WRITE, [], false, null, $creates),
                'its output schema must have a remoteId property',
            ],
            'a create declaring not_linked' => [
                new OperationDescriptor('make', $plain, $record, SideEffectClass::EXTERNAL_WRITE, ['not_linked'], false, null, $creates),
                'cannot declare not_linked',
            ],
            'a target without a remoteId input' => [
                new OperationDescriptor('edit', $plain, $plain, SideEffectClass::EXTERNAL_WRITE, [], false, null, $targets),
                'its input schema must have a remoteId property',
            ],
            'a target requiring remoteId' => [
                new OperationDescriptor('edit', $record + ['required' => ['remoteId']], $plain, SideEffectClass::EXTERNAL_WRITE, [], false, null, $targets),
                'must not be required',
            ],
        ];
    }

    /**
     * A link role or remote type that is not valid is refused when the declaration is built.
     *
     * @return void
     */
    public function testRefusesAnInvalidLinkRoleOrRemoteType()
    {
        foreach ([['updates', 'fake.record'], ['creates', 'Fake Record'], ['targets', '']] as list($role, $type)) {
            try {
                new OperationLink($role, $type);
                $this->fail("{$role} {$type} was accepted.");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
