<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components\Docs;

use Gaia\Libraries\Docs\DocversionStore;
use Gaia\MVC\REST\Controllers\Components\Docs\DocHistoryComponent;
use PHPUnit\Framework\TestCase;
use Phalcon\Events\Event;

/**
 * Unit tests for the doc history cleanup on doc delete (store mocked).
 */
class DocHistoryComponentTest extends TestCase
{
    public function testDeleteRemovesTheHistoryOfThatDocOnly()
    {
        $store = $this->createMock(DocversionStore::class);
        $store->expects($this->once())->method('deleteAllForDoc')->with('doc-1')->willReturn(3);

        $component = new DocHistoryComponent($store);
        $component->afterDelete(new Event('rest:afterDelete', null), null, (object) array('id' => 'doc-1'));
    }

    public function testFailedCleanupDoesNotFailTheDelete()
    {
        $store = $this->createMock(DocversionStore::class);
        $store->expects($this->once())->method('deleteAllForDoc')->willThrowException(new \RuntimeException('db down'));

        $component = new DocHistoryComponent($store);
        $previous = ini_set('error_log', sys_get_temp_dir() . '/dochistory-test.log');
        try {
            $component->afterDelete(new Event('rest:afterDelete', null), null, (object) array('id' => 'doc-1'));
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $this->addToAssertionCount(1);
    }

    public function testDocWithoutIdRemovesNothing()
    {
        $store = $this->createMock(DocversionStore::class);
        $store->expects($this->never())->method('deleteAllForDoc');

        $component = new DocHistoryComponent($store);
        $component->afterDelete(new Event('rest:afterDelete', null), null, (object) array());
    }
}
