<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Telemetry\ProtectionLog;
use Phalcon\Db\Adapter\AdapterInterface;

/**
 * The queue ceiling (system limit queue.ceiling) applied to bulk enqueues (Reliability §4.3, Runtime D-014): with as
 * many queued jobs as the ceiling, or more, a bulk job is refused. A queue count or a limit that cannot be read lets
 * the job in (fail open, like the pressure signals).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class QueueCeiling
{
    /**
     * @var CoreLoadReader
     */
    private $load;

    /**
     * @var LimitResolver|null Resolved on first use
     */
    private $limits;

    /**
     * @var ProtectionLog
     */
    private $protectionLog;

    public function __construct(CoreLoadReader $load, ?LimitResolver $limits = null, ?ProtectionLog $protectionLog = null)
    {
        $this->protectionLog = $protectionLog ?? new ProtectionLog();
        $this->load = $load;
        $this->limits = $limits;
    }

    /**
     * @param AdapterInterface $db
     * @return self
     */
    public static function onConnection(AdapterInterface $db): self
    {
        return new self(new CoreLoadReader($db));
    }

    /**
     * @return void
     * @throws QueueCeilingReached When the queue is at the ceiling
     */
    public function guard(): void
    {
        $ceiling = $this->ceiling();
        if ($ceiling === null) {
            return;
        }
        $queued = $this->load->queuedJobs();
        if ($queued !== null && $queued >= $ceiling) {
            $this->protectionLog->bulkRefused($queued, $ceiling);
            throw new QueueCeilingReached(sprintf('%d queued jobs, at or above the ceiling of %d', $queued, $ceiling));
        }
    }

    /**
     * @return int|null
     */
    private function ceiling(): ?int
    {
        try {
            $this->limits = $this->limits ?? LimitResolver::fromConfig();
            $value = $this->limits->effective('queue.ceiling');
        } catch (\Throwable $e) {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
