<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ConnectorCatalog: one entry per connector version, the latest flagged, and the connector's
 * fields, operations and triggers described.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorCatalogTest extends TestCase
{
    /**
     * @return array[]
     */
    private function entries(): array
    {
        return (new ConnectorCatalog(ConnectorRegistry::fromFile(__DIR__ . '/fixtures/integrations.php')))->all();
    }

    /**
     * @return void
     */
    public function testListsEachVersionAndFlagsTheLatest()
    {
        $entries = $this->entries();

        $this->assertSame(['1', '2'], array_column($entries, 'version'));
        $this->assertSame([false, true], array_column($entries, 'latest'));
        $this->assertSame('fake', $entries[0]['key']);
    }

    /**
     * @return void
     */
    public function testDescribesFieldsOperationsAndTriggers()
    {
        $entry = $this->entries()[0];

        $this->assertSame(
            ['name' => 'token', 'label' => 'API token', 'type' => 'string', 'required' => true, 'secret' => true],
            $entry['configFields'][2]
        );
        $this->assertEqualsCanonicalizing(
            ['name', 'sideEffectClass', 'inputSchema', 'outputSchema', 'businessOutcomes', 'idempotent'],
            array_keys($entry['operations'][0])
        );
        $this->assertSame(['item.created', 'item.deleted'], array_column($entry['triggers'], 'eventType'));
    }

    /**
     * @return void
     */
    public function testAnEmptyRegistryHasNoEntries()
    {
        $this->assertSame([], (new ConnectorCatalog(new ConnectorRegistry([])))->all());
    }

    /**
     * @return void
     */
    public function testConfigFieldsCarryOnlyTheirDescription()
    {
        foreach ($this->entries() as $entry) {
            foreach ($entry['configFields'] as $field) {
                $this->assertSame(['name', 'label', 'type', 'required', 'secret'], array_keys($field));
            }
        }
    }
}
