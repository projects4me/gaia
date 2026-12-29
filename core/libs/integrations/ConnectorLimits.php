<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A connector's limits (Integrations D-001): how long a call may take to connect and in total, how many calls one
 * connection may have running at once, the HTTP error statuses it treats as retryable beyond the runtime's own
 * (Runtime D-003: 408, 425, 429 and 5xx), and the largest inbound webhook body it accepts (Integrations D-007).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorLimits
{
    /**
     * The largest webhook body accepted unless a connector says otherwise: 1 MB (PP-009).
     */
    public const DEFAULT_MAX_WEBHOOK_BYTES = 1048576;

    /**
     * The longest a field-choices call may take in total (Integrations D-026): the editor waits for the answer, so it
     * gets less time than an operation's call.
     */
    public const FIELD_OPTIONS_TIMEOUT_SECONDS = 10;

    private int $maxWebhookBytes;
    private int $connectTimeoutSeconds;
    private int $totalTimeoutSeconds;
    private int $concurrencyPerConnection;
    private ?RateLimit $rateLimit;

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
     * @param int $maxWebhookBytes The largest webhook body the connector accepts, at least 1
     * @throws \InvalidArgumentException When a value is out of range
     */
    public function __construct(int $connectTimeoutSeconds = 3, int $totalTimeoutSeconds = 15, int $concurrencyPerConnection = 1, array $retryableStatuses = [], int $maxWebhookBytes = self::DEFAULT_MAX_WEBHOOK_BYTES)
    {
        if ($maxWebhookBytes < 1) {
            throw new \InvalidArgumentException('The largest webhook body must be at least 1 byte.');
        }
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
        $this->maxWebhookBytes = $maxWebhookBytes;
        $this->rateLimit = null;
    }

    /**
     * @param RateLimit $rateLimit
     * @return self These limits with the remote's rate limit
     */
    public function withRateLimit(RateLimit $rateLimit): self
    {
        $limits = clone $this;
        $limits->rateLimit = $rateLimit;

        return $limits;
    }

    /**
     * The limits of a field-choices call (Integrations D-026): the total timeout at most FIELD_OPTIONS_TIMEOUT_SECONDS
     * and the connect timeout at most that total; the rest unchanged.
     *
     * @return self
     */
    public function forFieldOptions(): self
    {
        $limits = clone $this;
        $limits->totalTimeoutSeconds = min($this->totalTimeoutSeconds, self::FIELD_OPTIONS_TIMEOUT_SECONDS);
        $limits->connectTimeoutSeconds = min($this->connectTimeoutSeconds, $limits->totalTimeoutSeconds);

        return $limits;
    }

    /**
     * @return RateLimit|null The remote's rate limit, null when none is declared
     */
    public function rateLimit(): ?RateLimit
    {
        return $this->rateLimit;
    }

    /**
     * The largest inbound webhook body, in bytes; a longer one is refused before it is verified.
     * @return int
     */
    public function maxWebhookBytes(): int
    {
        return $this->maxWebhookBytes;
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
