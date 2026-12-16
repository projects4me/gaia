<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\CoreLoadReader;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * The core load reader (Reliability §4.3): connections in use and max_connections, the queued jobs, and no value
 * (fail open) when the database read fails.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CoreLoadReaderTest extends TestCase
{
    public function testReadsConnectionsAndQueuedJobs(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnCallback(function (string $sql, $mode = null, $bind = []) {
            if (strpos($sql, 'pg_stat_activity') !== false) {
                return ['inUse' => '12', 'max' => '100'];
            }
            $this->assertSame(['queued'], $bind);

            return ['queued' => '42'];
        });
        $reader = new CoreLoadReader($db);

        $this->assertSame(['inUse' => 12, 'max' => 100], $reader->connections());
        $this->assertSame(42, $reader->queuedJobs());
    }

    public function testAFailedReadGivesNoValue(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willThrowException(new \PDOException('server closed the connection'));
        $reader = new CoreLoadReader($db);

        $this->assertNull($reader->connections());
        $this->assertNull($reader->queuedJobs());
    }
}
