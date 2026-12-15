<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * The limits one expression is validated and evaluated under (Transform doc §5,
 * PP-013), read from `config/transform.php`. A missing or invalid value falls
 * back to the doc's default.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformLimits
{
    /**
     * The doc's defaults, by setting name.
     */
    public const DEFAULTS = [
        'maxNodes' => 500,
        'maxSteps' => 10000,
        'maxListLength' => 1000,
        'maxOutputBytes' => 262144,
    ];

    /**
     * @var int
     */
    private $maxNodes;

    /**
     * @var int
     */
    private $maxSteps;

    /**
     * @var int
     */
    private $maxListLength;

    /**
     * @var int
     */
    private $maxOutputBytes;

    /**
     * @param array $config Any of the DEFAULTS keys; each must be a positive integer
     */
    public function __construct(array $config = [])
    {
        $this->maxNodes = self::positive($config, 'maxNodes');
        $this->maxSteps = self::positive($config, 'maxSteps');
        $this->maxListLength = self::positive($config, 'maxListLength');
        $this->maxOutputBytes = self::positive($config, 'maxOutputBytes');
    }

    /**
     * The limits from the loaded configuration (`$settings->transform`).
     *
     * @return TransformLimits
     */
    public static function fromSettings(): TransformLimits
    {
        global $settings;
        $transform = $settings->transform ?? null;
        if (is_object($transform) && method_exists($transform, 'toArray')) {
            $transform = $transform->toArray();
        }

        return new self(is_array($transform) ? $transform : []);
    }

    /**
     * These limits with some replaced, e.g. a conformance case's own limits.
     *
     * @param array $overrides
     * @return TransformLimits
     */
    public function with(array $overrides): TransformLimits
    {
        return new self(array_replace($this->toArray(), $overrides));
    }

    /**
     * @return int The most nodes an expression may have
     */
    public function maxNodes(): int
    {
        return $this->maxNodes;
    }

    /**
     * @return int The most nodes one evaluation may evaluate, counting each repeat
     */
    public function maxSteps(): int
    {
        return $this->maxSteps;
    }

    /**
     * @return int The most items any list in an evaluation may have
     */
    public function maxListLength(): int
    {
        return $this->maxListLength;
    }

    /**
     * @return int The most bytes the result (as JSON) or any string in an evaluation may have
     */
    public function maxOutputBytes(): int
    {
        return $this->maxOutputBytes;
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'maxNodes' => $this->maxNodes,
            'maxSteps' => $this->maxSteps,
            'maxListLength' => $this->maxListLength,
            'maxOutputBytes' => $this->maxOutputBytes,
        ];
    }

    /**
     * @param array  $config
     * @param string $name
     * @return int
     */
    private static function positive(array $config, string $name): int
    {
        $value = filter_var($config[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? self::DEFAULTS[$name] : $value;
    }
}
