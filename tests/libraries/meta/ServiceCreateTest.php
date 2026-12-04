<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Meta;

use Gaia\Libraries\Meta\ServiceCreate;
use PHPUnit\Framework\TestCase;

/**
 * A resource that opens create to service tokens (D-076) is validated when
 * its metadata is loaded: it may not stamp the current user, and the field
 * that records the creating service must be a system field.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceCreateTest extends TestCase
{
    public function testMetadataThatDoesNotOpenCreateIsNotChecked()
    {
        $metadata = [
            'behaviors' => ['createdUserBehavior', 'auditBehavior'],
            'acl' => ['service' => ['actions' => ['get', 'update'], 'kinds' => ['runtime']]],
        ];

        $this->assertSame($metadata, ServiceCreate::apply('Widget', $metadata));
        $this->assertSame([], ServiceCreate::apply('Widget', []));
    }

    public function testAnOptInWithoutUserStampingIsAccepted()
    {
        $metadata = self::optIn(['dateCreatedBehavior', 'softDeleteBehavior'], ['system' => true]);

        $this->assertSame($metadata, ServiceCreate::apply('Sprocket', $metadata));
    }

    public function testAnOptInWithAUserStampingBehaviorFailsAtLoad()
    {
        foreach (ServiceCreate::USER_STAMPING_BEHAVIORS as $behavior) {
            try {
                ServiceCreate::apply('Sprocket', self::optIn(['dateCreatedBehavior', $behavior]));
                $this->fail("{$behavior} was accepted");
            } catch (\Gaia\Exception\Exception $e) {
                $this->assertSame(
                    "Model Sprocket opens create to services but uses {$behavior}, which stamps the current user, "
                        . 'and a service has none.',
                    $e->getMessage()
                );
            }
        }
    }

    public function testAClientFieldThatIsNotASystemFieldFailsAtLoad()
    {
        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage("Model Sprocket opens create to services but declares 'serviceClientId' without");

        ServiceCreate::apply('Sprocket', self::optIn([], []));
    }

    public function testACreateOpenedByOneRuleOfAListIsChecked()
    {
        $metadata = self::optIn(['auditBehavior']);
        $metadata['acl']['service'] = [
            ['actions' => ['get'], 'kinds' => ['runtime'], 'filter' => 'Sprocket.deleted = 0'],
            $metadata['acl']['service'],
        ];

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage('Model Sprocket opens create to services but uses auditBehavior');

        ServiceCreate::apply('Sprocket', $metadata);
    }

    public function testAListWithoutCreateIsNotChecked()
    {
        $metadata = [
            'behaviors' => ['auditBehavior'],
            'acl' => ['service' => [
                ['actions' => ['get'], 'kinds' => ['runtime']],
                ['actions' => ['get', 'update'], 'kinds' => ['hermes'], 'filter' => 'Sprocket.deleted = 0'],
            ]],
        ];

        $this->assertSame($metadata, ServiceCreate::apply('Sprocket', $metadata));
    }

    /**
     * Metadata that opens create to hermes.
     *
     * @param  string[]   $behaviors
     * @param  array|null $clientField The serviceClientId field metadata, or null for none
     * @return array
     */
    private static function optIn(array $behaviors, ?array $clientField = null)
    {
        $fields = ['name' => ['name' => 'name', 'type' => 'varchar']];
        if ($clientField !== null) {
            $fields['serviceClientId'] = ['name' => 'serviceClientId', 'type' => 'varchar'] + $clientField;
        }

        return [
            'fields' => $fields,
            'behaviors' => $behaviors,
            'acl' => ['service' => ['actions' => ['create'], 'kinds' => ['hermes'], 'fields' => ['name']]],
        ];
    }
}
