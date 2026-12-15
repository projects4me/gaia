<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Utils;

/**
 * A database connection stand-in for the Savepoint tests: it says
 * whether a transaction is open and records the savepoint calls.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FakeTransactionConnection
{
    /**
     * @var string[] create, release or rollback, in order
     */
    public $calls = [];

    /**
     * @var bool
     */
    private $underTransaction;

    /**
     * @param bool $underTransaction
     */
    public function __construct($underTransaction)
    {
        $this->underTransaction = $underTransaction;
    }

    /**
     * @return bool
     */
    public function isUnderTransaction()
    {
        return $this->underTransaction;
    }

    /**
     * @param  string $name
     * @return bool
     */
    public function createSavepoint($name)
    {
        $this->calls[] = 'create';
        return true;
    }

    /**
     * @param  string $name
     * @return bool
     */
    public function releaseSavepoint($name)
    {
        $this->calls[] = 'release';
        return true;
    }

    /**
     * @param  string $name
     * @return bool
     */
    public function rollbackSavepoint($name)
    {
        $this->calls[] = 'rollback';
        return true;
    }
}
