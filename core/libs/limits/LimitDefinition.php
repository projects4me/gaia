<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * One reliability setting of the limits catalog (Limits D-001): its key, unit, default, the smallest value it takes,
 * its system maximum (null when it has none) and the layers allowed to override it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class LimitDefinition
{
    /**
     * The layers a value can come from, from the most general to the most specific.
     */
    public const LAYER_SYSTEM = 'system';
    public const LAYER_CONNECTOR = 'connector';
    public const LAYER_WORKSPACE = 'workspace';
    public const LAYER_CONNECTION = 'connection';
    public const LAYER_WORKFLOW = 'workflow';
    public const LAYER_JOB_KIND = 'jobKind';

    public const LAYERS = [
        self::LAYER_SYSTEM,
        self::LAYER_CONNECTOR,
        self::LAYER_WORKSPACE,
        self::LAYER_CONNECTION,
        self::LAYER_WORKFLOW,
        self::LAYER_JOB_KIND,
    ];

    /**
     * Units; every unit but `factor` takes whole numbers only.
     */
    public const UNIT_SECONDS = 'seconds';
    public const UNIT_MINUTES = 'minutes';
    public const UNIT_MILLISECONDS = 'milliseconds';
    public const UNIT_COUNT = 'count';
    public const UNIT_BYTES = 'bytes';
    public const UNIT_PERCENT = 'percent';
    public const UNIT_FACTOR = 'factor';

    public const UNITS = [
        self::UNIT_SECONDS,
        self::UNIT_MINUTES,
        self::UNIT_MILLISECONDS,
        self::UNIT_COUNT,
        self::UNIT_BYTES,
        self::UNIT_PERCENT,
        self::UNIT_FACTOR,
    ];

    private string $key;
    private string $unit;

    /**
     * @var int|float
     */
    private $default;

    /**
     * @var int|float
     */
    private $minimum;

    /**
     * @var int|float|null
     */
    private $maximum;

    /**
     * @var string[]
     */
    private array $overridableBy;

    /**
     * @param string $key Dotted key, e.g. external.totalTimeoutSeconds
     * @param string $unit One of UNITS
     * @param int|float $default
     * @param int|float $minimum
     * @param int|float|null $maximum Null when the setting has no system maximum
     * @param string[] $overridableBy Layers from LAYERS; `system` (the Settings row) is always included
     * @throws \InvalidArgumentException When the definition is inconsistent
     */
    public function __construct(string $key, string $unit, $default, $minimum, $maximum, array $overridableBy)
    {
        if (!in_array($unit, self::UNITS, true)) {
            throw new \InvalidArgumentException("Limit {$key}: unknown unit {$unit}.");
        }
        foreach ($overridableBy as $layer) {
            if (!in_array($layer, self::LAYERS, true)) {
                throw new \InvalidArgumentException("Limit {$key}: unknown layer {$layer}.");
            }
        }
        if (!is_int($default) && !is_float($default) || !is_int($minimum) && !is_float($minimum)) {
            throw new \InvalidArgumentException("Limit {$key}: default and minimum must be numbers.");
        }
        if ($maximum !== null && (!is_int($maximum) && !is_float($maximum) || $maximum < $minimum)) {
            throw new \InvalidArgumentException("Limit {$key}: the maximum must be a number of at least the minimum.");
        }
        if ($default < $minimum || $maximum !== null && $default > $maximum) {
            throw new \InvalidArgumentException("Limit {$key}: the default must lie between the minimum and the maximum.");
        }

        $this->key = $key;
        $this->unit = $unit;
        $this->default = $default;
        $this->minimum = $minimum;
        $this->maximum = $maximum;
        $this->overridableBy = array_values(array_unique(array_merge([self::LAYER_SYSTEM], $overridableBy)));
    }

    public function key(): string
    {
        return $this->key;
    }

    public function unit(): string
    {
        return $this->unit;
    }

    /**
     * @return int|float
     */
    public function default()
    {
        return $this->default;
    }

    /**
     * @return int|float
     */
    public function minimum()
    {
        return $this->minimum;
    }

    /**
     * @return int|float|null
     */
    public function maximum()
    {
        return $this->maximum;
    }

    /**
     * @return string[]
     */
    public function overridableBy(): array
    {
        return $this->overridableBy;
    }

    public function allows(string $layer): bool
    {
        return in_array($layer, $this->overridableBy, true);
    }

    /**
     * A raw value as a number of this setting's unit, or null when it is not one (whole numbers only, except
     * factors). Range is not checked here.
     *
     * @param mixed $value
     * @return int|float|null
     */
    public function parse($value)
    {
        if (is_bool($value) || $value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
        }
        if ($this->unit === self::UNIT_FACTOR) {
            return is_numeric($value) ? $value + 0 : null;
        }
        if (is_float($value)) {
            return floor($value) === $value ? (int) $value : null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * A raw value as this setting takes it: a number of its unit and at least its minimum, or null. Values above
     * the maximum are kept here; the resolver caps the result.
     *
     * @param mixed $value
     * @return int|float|null
     */
    public function accept($value)
    {
        $parsed = $this->parse($value);

        return $parsed === null || $parsed < $this->minimum ? null : $parsed;
    }

    /**
     * A value capped by the maximum.
     *
     * @param int|float $value
     * @return int|float
     */
    public function cap($value)
    {
        return $this->maximum !== null && $value > $this->maximum ? $this->maximum : $value;
    }

    /**
     * The same setting with another default and maximum (from the environment, config/limits.php).
     *
     * @param int|float|null $default Null keeps the current default
     * @param int|float|null $maximum Null keeps the current maximum
     * @return self
     */
    public function withConfigured($default, $maximum): self
    {
        $max = $maximum !== null ? $maximum : $this->maximum;
        $value = $default !== null ? $default : $this->default;
        if ($max !== null && $value > $max) {
            $value = $max;
        }

        return new self($this->key, $this->unit, $value, $this->minimum, $max, $this->overridableBy);
    }

    /**
     * What the UI shows next to the setting: unit, default, maximum and who may override it.
     *
     * @return array
     */
    public function describe(): array
    {
        return [
            'unit' => $this->unit,
            'default' => $this->default,
            'minimum' => $this->minimum,
            'maximum' => $this->maximum,
            'overridableBy' => $this->overridableBy,
        ];
    }
}
