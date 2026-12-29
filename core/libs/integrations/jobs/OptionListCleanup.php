<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Removes the option lists older than a day (Integrations D-026): the `integrationoptionlist.cleanup` system schedule
 * queues the job daily, and OptionListCleanupHandler calls this. Rows are deleted for good: a list is a scratch result.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionListCleanup
{
    public const KIND = 'integrationoptionlist.cleanup';

    /**
     * How long an option list is kept, in days.
     */
    public const KEEP_DAYS = 1;

    private AdapterInterface $db;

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
            'DELETE FROM integration_option_lists WHERE "dateCreated" < ?',
            [$cutoff->format('Y-m-d H:i:s')]
        );

        return (int) $this->db->affectedRows();
    }
}
