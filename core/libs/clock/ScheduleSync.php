<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Brings the schedules of one owner in line with the list the code declares (Clock D-001, D-005): a listed schedule is
 * defined and active, a stored one of the owner that is no longer listed is disabled. Idempotent; each sync holds an
 * advisory lock for its transaction, so workers starting together, and a workflow activated meanwhile, take turns and
 * create each schedule once. At worker start the system registry and each ScheduleSource are synced, each in a
 * transaction of its own. The list wins: a listed schedule that an operator paused or disabled is made active again at
 * the next sync. After the schedules, each TimerSource queues the timers its waiting work is missing, in a transaction
 * of its own (e.g. the deadline timers of 'Run agent' steps that were waiting at deploy).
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
     * @var ScheduleSource[]
     */
    private $sources;

    /**
     * @var TimerSource[]
     */
    private $timerSources;

    /**
     * @param AdapterInterface $db        The connection the sync's transaction runs on
     * @param ScheduleStore    $store     On the same connection
     * @param Schedules        $schedules On the same connection
     * @param ScheduleSource[] $sources   Synced by syncAll after the system registry
     * @param TimerSource[]    $timerSources Run by syncAll after the schedules
     */
    public function __construct(
        AdapterInterface $db,
        ScheduleStore $store,
        Schedules $schedules,
        array $sources = [],
        array $timerSources = []
    ) {
        $this->db = $db;
        $this->store = $store;
        $this->schedules = $schedules;
        $this->sources = $sources;
        $this->timerSources = $timerSources;
    }

    /**
     * @param  AdapterInterface $db
     * @param  RuntimeConfig    $config
     * @param  ScheduleSource[] $sources
     * @param  TimerSource[]    $timerSources
     * @return self
     */
    public static function onConnection(
        AdapterInterface $db,
        RuntimeConfig $config,
        array $sources = [],
        array $timerSources = []
    ): self {
        return new self($db, new ScheduleStore($db), Schedules::onConnection($db, $config), $sources, $timerSources);
    }

    /**
     * Sync the system schedules, then each source's, then queue each timer source's missing timers, each in a
     * transaction of its own: one that fails does not keep the others from running.
     *
     * @param  string|null $file The system registry file; the app's by default
     * @return void
     * @throws \Throwable The first failure, after every sync was tried
     */
    public function syncAll(?string $file = null): void
    {
        $failure = null;
        $syncs = [function () use ($file) {
            $this->syncSystem($file);
        }];
        foreach ($this->sources as $source) {
            $syncs[] = function () use ($source) {
                $this->sync($source->ownerType(), $source->declared());
            };
        }
        foreach ($this->timerSources as $timerSource) {
            $syncs[] = function () use ($timerSource) {
                $this->inTransaction(function () use ($timerSource) {
                    $timerSource->queueMissing($this->db);
                });
            };
        }
        foreach ($syncs as $sync) {
            try {
                $sync();
            } catch (\Throwable $e) {
                $failure = $failure ?? $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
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
        $this->inTransaction(function () use ($ownerType, $declared) {
            $this->syncWithin($ownerType, $declared);
        });
    }

    /**
     * Run the work in a transaction of its own, rolled back when it throws.
     *
     * @param  callable $work
     * @return void
     */
    private function inTransaction(callable $work): void
    {
        $this->db->begin();
        try {
            $work();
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

    /**
     * Sync inside the caller's open transaction, under the same advisory lock: the listed schedules are defined and
     * active, and the owner type's live schedules whose name starts with the prefix but are not listed are disabled.
     *
     * @param  string $ownerType The owner type whose schedules are synced
     * @param  array  $declared  Definitions keyed by schedule name (see ScheduleDefinition; the owner type is set here)
     * @param  string $prefix    Only the stored schedules whose names start with it are disabled; all when empty
     * @return void
     * @throws \InvalidArgumentException When a definition is not valid
     * @throws \LogicException           When no transaction is open
     */
    public function syncWithin(string $ownerType, array $declared, string $prefix = ''): void
    {
        $this->store->requireTransaction();
        $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', Enum::FETCH_NUM, [self::LOCK]);
        foreach ($declared as $name => $definition) {
            $definition = ['name' => (string) $name, 'ownerType' => $ownerType] + $definition;
            $this->schedules->upsert($definition);
            $this->schedules->activate((string) $name);
        }
        foreach ($this->store->liveNamesOf($ownerType, $prefix) as $name) {
            if (!array_key_exists($name, $declared)) {
                $this->schedules->disable($name);
            }
        }
    }
}
