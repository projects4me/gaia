<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Utils;

use Gaia\Libraries\Utils\Savepoint;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeTransactionConnection.php';

/**
 * Unit tests for Savepoint: side work reports its failure instead of throwing,
 * and inside a transaction only its own savepoint is rolled back.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SavepointTest extends TestCase
{
    /**
     * Work that succeeds inside a transaction releases its savepoint.
     *
     * @return void
     */
    public function testSuccessReleasesTheSavepoint()
    {
        $connection = new FakeTransactionConnection(true);

        $this->assertNull((new Savepoint($connection, 'sp'))->run(function () {
            return null;
        }));
        $this->assertSame(['create', 'release'], $connection->calls);
    }

    /**
     * Work that reports a failure rolls back its savepoint and returns the reason.
     *
     * @return void
     */
    public function testAReportedFailureRollsBackTheSavepoint()
    {
        $connection = new FakeTransactionConnection(true);

        $this->assertSame('refused', (new Savepoint($connection, 'sp'))->run(function () {
            return 'refused';
        }));
        $this->assertSame(['create', 'rollback'], $connection->calls);
    }

    /**
     * A database error is caught, its savepoint rolled back, and its message returned.
     *
     * @return void
     */
    public function testADatabaseErrorRollsBackTheSavepoint()
    {
        $connection = new FakeTransactionConnection(true);

        $this->assertSame('unique violation', (new Savepoint($connection, 'sp'))->run(function () {
            throw new \PDOException('unique violation');
        }));
        $this->assertSame(['create', 'rollback'], $connection->calls);
    }

    /**
     * Outside a transaction no savepoint is made and a failure is still reported.
     *
     * @return void
     */
    public function testOutsideATransactionNoSavepointIsMade()
    {
        $connection = new FakeTransactionConnection(false);

        $this->assertSame('boom', (new Savepoint($connection, 'sp'))->run(function () {
            throw new \RuntimeException('boom');
        }));
        $this->assertSame([], $connection->calls);
    }
}
