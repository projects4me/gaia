<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\ServiceAccess;
use PHPUnit\Framework\TestCase;

/**
 * Resources open to service tokens only through their `acl.service`
 * metadata (D-066): the action, the service kind, and reads only.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Tests\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceAccessTest extends TestCase
{
    public function testOptedInResourceAllowsListedActionAndKind()
    {
        $this->assertTrue($this->access()->allows('Widget', 'get', 'runtime'));
    }

    public function testResourceWithoutServiceMetadataIsDenied()
    {
        $this->assertFalse($this->access()->allows('Gadget', 'get', 'runtime'));
    }

    public function testUnknownModelIsDenied()
    {
        $this->assertFalse($this->access()->allows('Nothing', 'get', 'runtime'));
    }

    public function testKindNotListedIsDenied()
    {
        $this->assertFalse($this->access()->allows('Widget', 'get', 'hermes'));
    }

    public function testActionNotListedIsDenied()
    {
        $this->assertFalse($this->access()->allows('Reading', 'get', 'runtime'));
    }

    public function testCreateIsOpenWhenListedWithoutAFilter()
    {
        $this->assertTrue($this->access()->allows('Widget', 'create', 'runtime'));
        $this->assertTrue($this->access()->allows('Sprocket', 'create', 'hermes'));
        $this->assertFalse($this->access()->allows('Sprocket', 'create', 'runtime'));
        $this->assertFalse($this->access()->allows('Gear', 'create', 'runtime'));
    }

    public function testDeleteIsDeniedEvenWhenListed()
    {
        $this->assertFalse($this->access()->allows('Widget', 'delete', 'runtime'));
    }

    public function testUpdateIsOpenOnlyWithARecordFilter()
    {
        $this->assertTrue($this->access()->allows('Widget', 'update', 'runtime'));
        $this->assertFalse($this->access()->allows('Gear', 'update', 'runtime'));
    }

    public function testOnlyListedFieldsMayBeWritten()
    {
        $this->assertTrue($this->access()->allowsFieldWrite('Widget', 'rotateSecret', 'runtime'));
        $this->assertFalse($this->access()->allowsFieldWrite('Widget', 'status', 'runtime'));
        $this->assertFalse($this->access()->allowsFieldWrite('Gear', 'rotateSecret', 'runtime'));
    }

    public function testRequiredScopeComesFromMetadata()
    {
        $this->assertSame('widget.rotate', $this->access()->requiredScope('Widget', 'update', 'runtime'));
        $this->assertNull($this->access()->requiredScope('Widget', 'get', 'runtime'));
        $this->assertNull($this->access()->requiredScope('Gadget', 'update', 'runtime'));
    }

    public function testRecordFilterComesFromMetadata()
    {
        $this->assertSame('Widget.shared = 1', $this->access()->recordFilter('Widget', 'runtime'));
        $this->assertNull($this->access()->recordFilter('Reading', 'runtime'));
        $this->assertNull($this->access()->recordFilter('Gadget', 'runtime'));
    }

    public function testEachKindIsAnsweredByItsOwnRule()
    {
        $access = $this->access();

        $this->assertSame('Shelf.bound = 1', $access->recordFilter('Shelf', 'runtime'));
        $this->assertSame('Shelf.deleted = 0', $access->recordFilter('Shelf', 'mnemosyne'));
        $this->assertNull($access->recordFilter('Shelf', 'hermes'));

        $this->assertTrue($access->allows('Shelf', 'get', 'runtime'));
        $this->assertFalse($access->allows('Shelf', 'update', 'runtime'));
        $this->assertTrue($access->allows('Shelf', 'update', 'mnemosyne'));
        $this->assertFalse($access->allows('Shelf', 'get', 'hermes'));

        $this->assertFalse($access->allowsFieldWrite('Shelf', 'label', 'runtime'));
        $this->assertTrue($access->allowsFieldWrite('Shelf', 'label', 'mnemosyne'));
        $this->assertNull($access->requiredScope('Shelf', 'update', 'runtime'));
        $this->assertSame('shelf.label', $access->requiredScope('Shelf', 'update', 'mnemosyne'));
        $this->assertFalse($access->ignoresGroups('Shelf', 'runtime'));
        $this->assertTrue($access->ignoresGroups('Shelf', 'mnemosyne'));
        $this->assertTrue($access->opensSystemField('Shelf', 'shelfHash', 'get', 'runtime'));
        $this->assertFalse($access->opensSystemField('Shelf', 'shelfHash', 'get', 'mnemosyne'));
    }

    public function testTheSingleRuleFormAnswersOnlyItsKinds()
    {
        $access = $this->access();

        $this->assertFalse($access->ignoresGroups('Widget', 'runtime'));
        $this->assertNull($access->recordFilter('Widget', 'hermes'));
        $this->assertFalse($access->allowsFieldWrite('Widget', 'rotateSecret', 'hermes'));
        $this->assertNull($access->requiredScope('Widget', 'update', 'hermes'));
    }

    /**
     * @return ServiceAccess
     */
    private function access()
    {
        return new ServiceAccess(new class {
            public function getModelMeta($modelName)
            {
                $meta = [
                    'Widget' => ['acl' => ['service' => [
                        'actions' => ['get', 'create', 'update', 'delete'],
                        'kinds' => ['runtime'],
                        'filter' => 'Widget.shared = 1',
                        'fields' => ['rotateSecret'],
                        'scopes' => ['update' => 'widget.rotate'],
                    ]]],
                    'Gear' => ['acl' => ['service' => [
                        'actions' => ['get', 'update'],
                        'kinds' => ['runtime'],
                    ]]],
                    'Reading' => ['acl' => ['service' => [
                        'actions' => ['list'],
                        'kinds' => ['runtime'],
                    ]]],
                    'Sprocket' => ['acl' => ['service' => [
                        'actions' => ['create'],
                        'kinds' => ['hermes'],
                        'fields' => ['name'],
                    ]]],
                    'Shelf' => ['acl' => ['service' => [
                        [
                            'actions' => ['get'],
                            'kinds' => ['runtime'],
                            'filter' => 'Shelf.bound = 1',
                            'systemFields' => ['shelfHash'],
                        ],
                        [
                            'actions' => ['get', 'update'],
                            'kinds' => ['mnemosyne'],
                            'filter' => 'Shelf.deleted = 0',
                            'fields' => ['label'],
                            'scopes' => ['update' => 'shelf.label'],
                            'ignoreGroups' => true,
                        ],
                    ]]],
                    'Gadget' => ['acl' => ['group' => 'Gadget']],
                ];
                if (!isset($meta[$modelName])) {
                    throw new \RuntimeException('unknown model');
                }

                return $meta[$modelName];
            }
        });
    }
}
