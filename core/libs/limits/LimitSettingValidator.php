<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * Checks a value saved on a Settings row of the group `limits` (Limits D-001): empty (use the config default), or a
 * number of the key's unit between its minimum and its maximum.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitSettingValidator
{
    private LimitCatalog $catalog;

    public function __construct(LimitCatalog $catalog)
    {
        $this->catalog = $catalog;
    }

    /**
     * Why the value can't be saved, or null when it can.
     *
     * @param string $key The setting's name
     * @param mixed $value
     * @return string|null
     */
    public function problem(string $key, $value): ?string
    {
        // Empty is always allowed, so a row left from a removed key can still be cleared.
        if ($value === null || is_string($value) && trim($value) === '') {
            return null;
        }
        if (!$this->catalog->has($key)) {
            return "{$key} is not a known limit.";
        }

        $definition = $this->catalog->get($key);
        $number = $definition->parse($value);
        if ($number === null) {
            return $definition->unit() === LimitDefinition::UNIT_FACTOR
                ? "{$key} must be a number."
                : "{$key} must be a whole number of {$definition->unit()}.";
        }
        if ($number < $definition->minimum()) {
            return "{$key} must be at least {$definition->minimum()}.";
        }
        if ($definition->maximum() !== null && $number > $definition->maximum()) {
            return "{$key} must be at most {$definition->maximum()}.";
        }

        return null;
    }
}
