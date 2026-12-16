<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A job to enqueue (Runtime D-001): its lane and kind, its payload and the options that shape how it is claimed. It
 * checks its own values so a bad job is refused before it reaches the caller's transaction.
 *
 * Options: priority (lower first, default 100), dueAt (not before, default now), maxAttempts (default: the kind's
 * maxAttempts in config/runtime.php), idempotencyKey (unique among live jobs), concurrencyKey (capped leases per
 * key), groupKey (a second concurrency key, capped and held the same way, other than concurrencyKey; Runtime D-013), runId, stepId, traceparent, expected (true for a timer with business meaning: the queue sets its expectBy to
 * dueAt plus the configured timer grace, so the overdue view reports it when it has not run by then; Clock D-003).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NewJob
{
    public const DEFAULT_PRIORITY = 100;

    /**
     * The longest value each text option may have (the column lengths of Job).
     */
    private const LENGTHS = [
        'lane' => 20,
        'kind' => 60,
        'idempotencyKey' => 255,
        'concurrencyKey' => 255,
        'groupKey' => 255,
        'runId' => 36,
        'stepId' => 36,
        'traceparent' => 55,
    ];

    /**
     * @var string
     */
    private $lane;

    /**
     * @var string
     */
    private $kind;

    /**
     * @var string The payload as JSON
     */
    private $payload;

    /**
     * @var int
     */
    private $priority = self::DEFAULT_PRIORITY;

    /**
     * @var string|null In UTC ('Y-m-d H:i:s')
     */
    private $dueAt;

    /**
     * @var int|null Null for the kind's configured maxAttempts
     */
    private $maxAttempts;

    /**
     * @var string|null
     */
    private $idempotencyKey;

    /**
     * @var string|null
     */
    private $concurrencyKey;

    /**
     * @var string|null
     */
    private $groupKey;

    /**
     * @var string|null
     */
    private $runId;

    /**
     * @var string|null
     */
    private $stepId;

    /**
     * @var string|null
     */
    private $traceparent;

    /**
     * @var bool
     */
    private $expected = false;

    /**
     * @param string $lane
     * @param string $kind
     * @param array $payload
     * @param array $options See the class description
     * @throws \InvalidArgumentException When a value is missing, too long or of the wrong kind, or an option is unknown
     */
    public function __construct(string $lane, string $kind, array $payload = [], array $options = [])
    {
        $this->lane = self::text('lane', $lane, true);
        $this->kind = self::text('kind', $kind, true);
        $json = json_encode($payload);
        if ($json === false) {
            throw new \InvalidArgumentException('The job payload cannot be written as JSON.');
        }
        $this->payload = $json;

        foreach ($options as $name => $value) {
            $this->option((string) $name, $value);
        }
        if ($this->groupKey !== null && $this->groupKey === $this->concurrencyKey) {
            throw new \InvalidArgumentException('The job options concurrencyKey and groupKey must differ.');
        }
    }

    /**
     * @return string
     */
    public function lane(): string
    {
        return $this->lane;
    }

    /**
     * @return string
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * The job's own backoffs: the `retry` entry of a payload (baseSeconds, maxBackoffSeconds), which the failure policy
     * applies over the kind's settings. Empty when the payload has none or is not JSON.
     *
     * @param string $payload The payload as JSON
     * @return array
     */
    public static function retryOf(string $payload): array
    {
        $decoded = json_decode($payload, true);

        return is_array($decoded) && is_array($decoded['retry'] ?? null) ? $decoded['retry'] : [];
    }

    /**
     * @return string The payload as JSON
     */
    public function payload(): string
    {
        return $this->payload;
    }

    /**
     * @return int
     */
    public function priority(): int
    {
        return $this->priority;
    }

    /**
     * @return string|null When the job is due, in UTC ('Y-m-d H:i:s'); null for now
     */
    public function dueAt(): ?string
    {
        return $this->dueAt;
    }

    /**
     * @return int|null Null when the queue takes the kind's configured maxAttempts
     */
    public function maxAttempts(): ?int
    {
        return $this->maxAttempts;
    }

    /**
     * @return string|null
     */
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /**
     * @return string|null
     */
    public function concurrencyKey(): ?string
    {
        return $this->concurrencyKey;
    }

    /**
     * @return string|null The job's second concurrency key
     */
    public function groupKey(): ?string
    {
        return $this->groupKey;
    }

    /**
     * @return string|null
     */
    public function runId(): ?string
    {
        return $this->runId;
    }

    /**
     * @return string|null
     */
    public function stepId(): ?string
    {
        return $this->stepId;
    }

    /**
     * @return string|null
     */
    public function traceparent(): ?string
    {
        return $this->traceparent;
    }

    /**
     * @return bool True when the job is a timer the overdue view checks (its expectBy is set)
     */
    public function expected(): bool
    {
        return $this->expected;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return void
     * @throws \InvalidArgumentException
     */
    private function option(string $name, $value): void
    {
        switch ($name) {
            case 'priority':
                $this->priority = self::integer($name, $value, 0);
                return;
            case 'maxAttempts':
                $this->maxAttempts = $value === null ? null : self::integer($name, $value, 1);
                return;
            case 'dueAt':
                if ($value !== null && !$value instanceof \DateTimeInterface) {
                    throw new \InvalidArgumentException('The job option dueAt must be a date and time.');
                }
                $this->dueAt = $value === null ? null : gmdate('Y-m-d H:i:s', $value->getTimestamp());
                return;
            case 'expected':
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException('The job option expected must be true or false.');
                }
                $this->expected = $value;
                return;
            case 'idempotencyKey':
            case 'concurrencyKey':
            case 'groupKey':
            case 'runId':
            case 'stepId':
            case 'traceparent':
                $this->$name = $value === null ? null : self::text($name, $value, false);
                return;
            default:
                throw new \InvalidArgumentException("Unknown job option {$name}.");
        }
    }

    /**
     * @param string $name
     * @param mixed $value
     * @param bool $required
     * @return string|null Null for an empty optional value
     * @throws \InvalidArgumentException
     */
    private static function text(string $name, $value, bool $required): ?string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException("The job option {$name} must be text.");
        }
        if ($value === '') {
            if ($required) {
                throw new \InvalidArgumentException("The job needs a {$name}.");
            }
            return null;
        }
        if (strlen($value) > self::LENGTHS[$name]) {
            throw new \InvalidArgumentException("The job's {$name} is longer than " . self::LENGTHS[$name] . '.');
        }

        return $value;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @param int $min
     * @return int
     * @throws \InvalidArgumentException
     */
    private static function integer(string $name, $value, int $min): int
    {
        if (!is_int($value) || $value < $min) {
            throw new \InvalidArgumentException("The job option {$name} must be a whole number of at least {$min}.");
        }

        return $value;
    }
}
