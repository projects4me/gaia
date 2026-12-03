<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models;

use Gaia\Exception\Conflict;
use Gaia\MVC\Models\Scheduletick;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for how a failed Scheduletick insert is raised (Schedules D-001):
 * a unique violation is a 409 Conflict, any other database error is rethrown.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduletickTest extends TestCase
{
    /**
     * @return void
     */
    public function testAUniqueViolationIsAConflictNamingTheTick()
    {
        $refusal = Scheduletick::refusal($this->pdoError('23505'), 'docs.reconcile', '2026-12-03 10:00:00');

        $this->assertInstanceOf(Conflict::class, $refusal);
        $this->assertStringContainsString('docs.reconcile', $refusal->getMessage());
        $this->assertStringContainsString('2026-12-03 10:00:00', $refusal->getMessage());
    }

    /**
     * @return void
     */
    public function testAnyOtherDatabaseErrorIsRethrownUnchanged()
    {
        $error = $this->pdoError('40001');

        $this->assertSame($error, Scheduletick::refusal($error, 'docs.reconcile', '2026-12-03 10:00:00'));
    }

    /**
     * PDOException's code is a SQLSTATE string, which its constructor cannot set.
     *
     * @param  string $sqlState
     * @return \PDOException
     */
    private function pdoError(string $sqlState): \PDOException
    {
        return new class ($sqlState) extends \PDOException {
            public function __construct(string $sqlState)
            {
                parent::__construct("SQLSTATE[{$sqlState}]");
                $this->code = $sqlState;
            }
        };
    }
}
