<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * A schedule's definition as its owner gives it (Clock D-001), checked: a unique name, the owner, exactly one of a
 * cron expression (read in an IANA timezone) and an interval in seconds, the work it queues (job kind, an open lane,
 * a JSON object payload) and the misfire policy, the configured one when none is given.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDefinition
{
    public const OWNER_TYPES = ['system', 'workflownode', 'integration'];

    /**
     * The longest value each text field may have (the column lengths of Schedule).
     */
    private const LENGTHS = [
        'name' => 100,
        'ownerId' => 36,
        'workspaceId' => 36,
        'expression' => 100,
        'timezone' => 64,
        'jobKind' => 60,
        'lane' => 20,
    ];

    /**
     * @var array
     */
    private $columns;

    /**
     * @var ScheduleOccurrences
     */
    private $occurrences;

    /**
     * @param array         $definition name, ownerType, ownerId, workspaceId, expression or intervalSeconds, timezone,
     *                                  jobKind, lane, payload (array), misfirePolicy
     * @param RuntimeConfig $config     For the open lanes and the default misfire policy
     * @throws \InvalidArgumentException When a value is missing, too long or not valid
     */
    public function __construct(array $definition, RuntimeConfig $config)
    {
        $columns = [];
        foreach (self::LENGTHS as $field => $length) {
            $columns[$field] = self::text($field, $definition[$field] ?? null, $length);
        }
        foreach (['name', 'jobKind', 'lane'] as $required) {
            if ($columns[$required] === null) {
                throw new \InvalidArgumentException("The schedule needs a {$required}.");
            }
        }
        if ($columns['jobKind'] === ScheduleFireJobs::KIND) {
            throw new \InvalidArgumentException("The schedule's jobKind cannot be " . ScheduleFireJobs::KIND . '.');
        }
        $columns['timezone'] = $columns['timezone'] ?? 'UTC';

        $columns['ownerType'] = $definition['ownerType'] ?? null;
        if (!in_array($columns['ownerType'], self::OWNER_TYPES, true)) {
            throw new \InvalidArgumentException(
                'The schedule needs an ownerType of ' . implode(', ', self::OWNER_TYPES) . '.'
            );
        }
        if (!$config->isOpenLane($columns['lane'])) {
            throw new \InvalidArgumentException("The schedule's lane '{$columns['lane']}' is not open.");
        }

        $interval = $definition['intervalSeconds'] ?? null;
        try {
            $this->occurrences = ScheduleOccurrences::of($columns['expression'], $interval, $columns['timezone']);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('The schedule ' . $e->getMessage(), 0, $e);
        }
        $columns['intervalSeconds'] = $columns['expression'] === null ? (int) $interval : null;

        $columns['payload'] = self::payload($definition['payload'] ?? []);
        $policy = $definition['misfirePolicy'] ?? null;
        if ($policy === null || $policy === '') {
            $policy = $config->misfirePolicy();
        }
        if (!in_array($policy, MisfirePolicy::POLICIES, true)) {
            throw new \InvalidArgumentException("The schedule has an unknown misfire policy '{$policy}'.");
        }
        $columns['misfirePolicy'] = $policy;

        $this->columns = $columns;
    }

    /**
     * @return array The definition's columns, as ScheduleStore writes them (payload as JSON)
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * @return string
     */
    public function name(): string
    {
        return $this->columns['name'];
    }

    /**
     * @return ScheduleOccurrences
     */
    public function occurrences(): ScheduleOccurrences
    {
        return $this->occurrences;
    }

    /**
     * Whether a stored schedule's occurrences differ from this definition's: another expression, interval or
     * timezone.
     *
     * @param  array $row
     * @return bool
     */
    public function changesTimingOf(array $row): bool
    {
        $interval = $row['intervalSeconds'] ?? null;

        return ($row['expression'] ?? null) !== $this->columns['expression']
            || ($interval === null ? null : (int) $interval) !== $this->columns['intervalSeconds']
            || ($row['timezone'] ?? 'UTC') !== $this->columns['timezone'];
    }

    /**
     * The occurrences of a stored schedule.
     *
     * @param  array $row
     * @return ScheduleOccurrences
     * @throws \InvalidArgumentException When the stored timing is not valid
     */
    public static function occurrencesOf(array $row): ScheduleOccurrences
    {
        return ScheduleOccurrences::of($row['expression'] ?? null, $row['intervalSeconds'] ?? null, $row['timezone'] ?? 'UTC');
    }

    /**
     * @param  string   $field
     * @param  mixed    $value
     * @param  int      $length
     * @return string|null Null when empty
     */
    private static function text(string $field, $value, int $length): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException("The schedule's {$field} must be text.");
        }
        if (strlen($value) > $length) {
            throw new \InvalidArgumentException("The schedule's {$field} must be at most {$length} characters.");
        }

        return $value;
    }

    /**
     * @param  mixed $payload
     * @return string The payload as a JSON object
     */
    private static function payload($payload): string
    {
        if (!is_array($payload) || ($payload !== [] && array_keys($payload) === range(0, count($payload) - 1))) {
            throw new \InvalidArgumentException("The schedule's payload must be an object.");
        }
        if (array_key_exists('slot', $payload)) {
            throw new \InvalidArgumentException("The schedule's payload cannot have a slot key.");
        }
        $json = json_encode($payload === [] ? new \stdClass() : $payload);
        if ($json === false) {
            throw new \InvalidArgumentException("The schedule's payload cannot be written as JSON.");
        }

        return $json;
    }
}
