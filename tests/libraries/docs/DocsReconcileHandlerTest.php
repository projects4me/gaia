<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocsReconcileHandler;
use Gaia\Libraries\Docs\DocversionStore;
use Gaia\Libraries\Docs\DocversionThinner;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the docs.reconcile handler only drives the store and the thinner (Docs D-010).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocsReconcileHandlerTest extends TestCase
{
    public function testThinsEachDocAndRemovesOrphans(): void
    {
        $old = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d H:i:s');
        $store = $this->createMock(DocversionStore::class);
        $calls = [];
        $store->method('docIdsToThin')->willReturnCallback(function ($now, $limit, $after) use (&$calls) {
            $calls[] = $after;

            return count($calls) === 1 ? ['doc-1'] : [];
        });
        $store->method('versionsOf')->with('doc-1')->willReturn([
            ['id' => 'a', 'kind' => 'auto', 'dateCreated' => $old],
            ['id' => 'b', 'kind' => 'auto', 'dateCreated' => $old],
        ]);
        $store->expects($this->once())->method('deleteVersions')->with(['a'])->willReturn(1);
        $store->method('deleteOrphanStates')->willReturn(2);

        $handler = new DocsReconcileHandler($store, new DocversionThinner());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $result = $handler->run($now, $now->modify('+20 seconds'));

        $this->assertSame(['thinned' => 1, 'orphanStates' => 2], $result);
        $this->assertSame(['', 'doc-1'], $calls);
    }

    public function testOneFailingDocDoesNotStopTheRest(): void
    {
        $old = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d H:i:s');
        $calls = 0;
        $store = $this->createMock(DocversionStore::class);
        $store->method('docIdsToThin')->willReturnCallback(function () use (&$calls) {
            return ++$calls === 1 ? ['bad', 'good'] : [];
        });
        $store->method('versionsOf')->willReturnCallback(function ($docId) use ($old) {
            if ($docId === 'bad') {
                throw new \RuntimeException('boom');
            }

            return [
                ['id' => 'a', 'kind' => 'auto', 'dateCreated' => $old],
                ['id' => 'b', 'kind' => 'auto', 'dateCreated' => $old],
            ];
        });
        $store->expects($this->once())->method('deleteVersions')->with(['a'])->willReturn(1);
        $store->method('deleteOrphanStates')->willReturn(0);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $result = (new DocsReconcileHandler($store, new DocversionThinner()))->run($now, $now->modify('+20 seconds'));

        $this->assertSame(1, $result['thinned']);
    }

    public function testDoesNothingPastTheDeadline(): void
    {
        $store = $this->createMock(DocversionStore::class);
        $store->expects($this->never())->method('docIdsToThin');
        $store->expects($this->never())->method('deleteOrphanStates');

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $result = (new DocsReconcileHandler($store, new DocversionThinner()))->run($now, $now->modify('-1 second'));

        $this->assertSame(['thinned' => 0, 'orphanStates' => 0], $result);
    }
}
