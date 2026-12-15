<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Runs one retention batch on its own: inside a transaction (a worker runs each job in one) the batch gets a savepoint,
 * so a batch that fails is rolled back alone and leaves the transaction usable for the next target; outside one, each
 * statement is its own transaction already and the batch runs as is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionBatchScope
{
    private const SAVEPOINT = 'retention_batch';

    /**
     * @var AdapterInterface|null
     */
    private $db;

    /**
     * @param AdapterInterface|null $db Null runs batches as they are (no database, as in unit tests).
     */
    public function __construct(?AdapterInterface $db = null)
    {
        $this->db = $db;
    }

    /**
     * @param  callable $batch Returns the rows deleted.
     * @return int
     * @throws \Throwable          What the batch threw, after its savepoint was rolled back.
     * @throws RetentionScopeBroken The savepoint could not be rolled back (the batch's error is its previous).
     */
    public function run(callable $batch): int
    {
        if ($this->db === null || !$this->db->isUnderTransaction()) {
            return (int) $batch();
        }
        $this->db->execute('SAVEPOINT ' . self::SAVEPOINT);
        try {
            $removed = (int) $batch();
        } catch (\Throwable $error) {
            try {
                $this->db->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            } catch (\Throwable $rollback) {
                throw new RetentionScopeBroken(
                    'retention savepoint rollback failed: ' . $rollback->getMessage(),
                    0,
                    $error
                );
            }
            throw $error;
        }
        $this->db->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT);

        return $removed;
    }
}
