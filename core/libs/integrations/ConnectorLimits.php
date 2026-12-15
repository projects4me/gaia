<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A connector's limits (Integrations D-001): how long a call may take to connect and in total, how many calls one
 * connection may have running at once, and the HTTP error statuses it treats as retryable beyond the runtime's own
 * (Runtime D-003: 408, 425, 429 and 5xx).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorLimits
{
    private int $connectTimeoutSeconds;
    private int $totalTimeoutSeconds;
    private int $concurrencyPerConnection;

    /**
     * @var int[]
     */
    private array $retryableStatuses;

    /**
     * The defaults follow the design's outbound push: connect 3 s, total 15 s, one call per connection at a time.
     *
     * @param int $connectTimeoutSeconds
     * @param int $totalTimeoutSeconds At least the connect timeout
     * @param int $concurrencyPerConnection
     * @param int[] $retryableStatuses Extra 4xx statuses to retry, e.g. 409 for an API that answers it while busy
     * @throws \InvalidArgumentException When a value is out of range
     */
    public function __construct(int $connectTimeoutSeconds = 3, int $totalTimeoutSeconds = 15, int $concurrencyPerConnection = 1, array $retryableStatuses = [])
    {
        if ($connectTimeoutSeconds < 1 || $totalTimeoutSeconds < $connectTimeoutSeconds) {
            throw new \InvalidArgumentException('Timeouts must be at least 1 s, and the total at least the connect timeout.');
        }
        if ($concurrencyPerConnection < 1) {
            throw new \InvalidArgumentException('Concurrency per connection must be at least 1.');
        }
        $statuses = [];
        foreach ($retryableStatuses as $status) {
            if (!is_int($status) || $status < 400 || $status > 599) {
                throw new \InvalidArgumentException('Retryable statuses must be HTTP error statuses (400-599); got ' . var_export($status, true) . '.');
            }
            $statuses[$status] = true;
        }
        $this->connectTimeoutSeconds = $connectTimeoutSeconds;
        $this->totalTimeoutSeconds = $totalTimeoutSeconds;
        $this->concurrencyPerConnection = $concurrencyPerConnection;
        $this->retryableStatuses = array_keys($statuses);
    }

    public function connectTimeoutSeconds(): int
    {
        return $this->connectTimeoutSeconds;
    }

    public function totalTimeoutSeconds(): int
    {
        return $this->totalTimeoutSeconds;
    }

    public function concurrencyPerConnection(): int
    {
        return $this->concurrencyPerConnection;
    }

    /**
     * @return int[]
     */
    public function retryableStatuses(): array
    {
        return $this->retryableStatuses;
    }
}
