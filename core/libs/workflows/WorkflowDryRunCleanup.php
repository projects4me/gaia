<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Removes the dry runs older than seven days (Workflows D-014): the `workflowdryrun.cleanup` system schedule queues the
 * job daily, and DryRunCleanupHandler calls this. Rows are deleted for good: a dry run is a scratch result, not a
 * record.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunCleanup
{
    /**
     * The job kind of the cleanup.
     */
    public const KIND = 'workflowdryrun.cleanup';

    /**
     * How long a dry run is kept, in days.
     */
    public const KEEP_DAYS = 7;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param  \DateTimeImmutable $now
     * @return int The rows removed.
     */
    public function run(\DateTimeImmutable $now)
    {
        $cutoff = $now->setTimezone(new \DateTimeZone('UTC'))->modify('-' . self::KEEP_DAYS . ' days');
        $this->db->execute(
            'DELETE FROM workflow_dry_runs WHERE "dateCreated" < ?',
            [$cutoff->format('Y-m-d H:i:s')]
        );

        return (int) $this->db->affectedRows();
    }
}
