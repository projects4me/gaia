<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Utils;

/**
 * Runs side work that must not break the caller's write: a failure, a
 * database error included, is reported instead of thrown. Inside a
 * transaction the work runs in a savepoint that is rolled back when it fails,
 * so the transaction stays usable; outside one each write stands on its own.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Utils
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Savepoint
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $connection;

    /**
     * @var string
     */
    private $name;

    /**
     * @param \Phalcon\Db\Adapter\AdapterInterface $connection The connection the work saves through
     * @param string                               $name       The savepoint's name
     */
    public function __construct($connection, $name)
    {
        $this->connection = $connection;
        $this->name = $name;
    }

    /**
     * @param  callable $work Returns null when it worked, or why it failed
     * @return string|null Why the work failed, null when it worked
     */
    public function run(callable $work)
    {
        $nested = $this->connection->isUnderTransaction();
        try {
            if ($nested) {
                $this->connection->createSavepoint($this->name);
            }
            $error = $work();
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if (!$nested) {
            return $error;
        }

        try {
            if ($error === null) {
                $this->connection->releaseSavepoint($this->name);
            } else {
                $this->connection->rollbackSavepoint($this->name);
            }
        } catch (\Throwable $e) {
            $error = $error ?? $e->getMessage();
        }
        return $error;
    }
}
