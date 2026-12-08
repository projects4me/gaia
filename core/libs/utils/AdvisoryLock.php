<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Utils;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * A Postgres transaction-scoped advisory lock on a name: two writers that
 * lock the same name run their check-then-write one after the other. The
 * lock is released when the transaction ends.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Utils
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AdvisoryLock
{
    /**
     * @var AdapterInterface
     */
    private $connection;

    /**
     * @param AdapterInterface $connection The connection the guarded write saves through.
     */
    public function __construct(AdapterInterface $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Wait for and take the lock on $name until the transaction ends.
     *
     * @param  string $name
     * @return void
     * @throws \LogicException When no transaction is open.
     */
    public function lock($name)
    {
        if (!$this->connection->isUnderTransaction()) {
            throw new \LogicException('An advisory lock can only be taken inside a transaction.');
        }

        $this->connection->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [(string) $name],
            [\Phalcon\Db\Column::BIND_PARAM_STR]
        );
    }
}
