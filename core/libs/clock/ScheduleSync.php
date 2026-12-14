<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Brings the schedules of one owner in line with the list the code declares (Clock D-001): a listed schedule is
 * defined and active, a stored one of the owner that is no longer listed is disabled. Idempotent; the whole sync is one
 * transaction under an advisory lock, so workers starting together take turns and create each schedule once. Other
 * owners' syncs use the same hook with their own owner type. The list wins: a listed schedule that an operator paused
 * or disabled is made active again at the next sync.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleSync
{
    public const SYSTEM = 'system';

    /**
     * The system registry file, relative to APP_PATH.
     */
    public const FILE = '/app/metadata/systemschedules.php';

    /**
     * The name hashed into the advisory lock key (pg_advisory_xact_lock).
     */
    private const LOCK = 'schedules.sync';

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var ScheduleStore
     */
    private $store;

    /**
     * @var Schedules
     */
    private $schedules;

    /**
     * @param AdapterInterface $db        The connection the sync's transaction runs on
     * @param ScheduleStore    $store     On the same connection
     * @param Schedules        $schedules On the same connection
     */
    public function __construct(AdapterInterface $db, ScheduleStore $store, Schedules $schedules)
    {
        $this->db = $db;
        $this->store = $store;
        $this->schedules = $schedules;
    }

    /**
     * @param  AdapterInterface $db
     * @param  RuntimeConfig    $config
     * @return self
     */
    public static function onConnection(AdapterInterface $db, RuntimeConfig $config): self
    {
        return new self($db, new ScheduleStore($db), Schedules::onConnection($db, $config));
    }

    /**
     * Sync the system schedules with the registry in app/metadata/systemschedules.php.
     *
     * @param  string|null $file The registry file; the app's by default
     * @return void
     */
    public function syncSystem(?string $file = null): void
    {
        $this->sync(self::SYSTEM, require ($file ?? APP_PATH . self::FILE));
    }

    /**
     * @param  string $ownerType The owner type whose schedules are synced
     * @param  array  $declared  Definitions keyed by schedule name (see ScheduleDefinition; the owner type is set here)
     * @return void
     * @throws \InvalidArgumentException When a definition is not valid; nothing is changed then
     */
    public function sync(string $ownerType, array $declared): void
    {
        $this->db->begin();
        try {
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', Enum::FETCH_NUM, [self::LOCK]);
            foreach ($declared as $name => $definition) {
                $definition = ['name' => (string) $name, 'ownerType' => $ownerType] + $definition;
                $this->schedules->upsert($definition);
                $this->schedules->activate((string) $name);
            }
            foreach ($this->store->liveNamesOf($ownerType) as $name) {
                if (!array_key_exists($name, $declared)) {
                    $this->schedules->disable($name);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            try {
                if ($this->db->isUnderTransaction()) {
                    $this->db->rollback();
                }
            } catch (\Throwable $rollbackFailure) {
                // Keep the original error: a failed rollback (a dropped connection) must not hide it.
            }
            throw $e;
        }
    }
}
