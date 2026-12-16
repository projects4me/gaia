<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * Checks the `limits` override of a connection, workflow or workspace (Limits D-002): a JSON object whose every key is
 * in the catalog and may be set by that layer, and whose every value is a number of the key's unit within its minimum
 * and maximum ({@see LimitSettingValidator} owns the range rule).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitOverrideValidator
{
    public const NOT_AN_OBJECT = 'limits must be a JSON object of limit key => number.';

    /**
     * What each layer is called in messages.
     */
    private const LAYER_NAMES = [
        LimitDefinition::LAYER_CONNECTION => 'a connection',
        LimitDefinition::LAYER_WORKFLOW => 'a workflow',
        LimitDefinition::LAYER_WORKSPACE => 'a workspace',
    ];

    private LimitCatalog $catalog;
    private LimitSettingValidator $values;

    public function __construct(LimitCatalog $catalog)
    {
        $this->catalog = $catalog;
        $this->values = new LimitSettingValidator($catalog);
    }

    /**
     * Why the override can't be saved on a record of this layer, or null when it can. The message names the key.
     *
     * @param string $layer One of LimitDefinition::LAYER_*
     * @param mixed $raw The submitted `limits` value
     * @return string|null
     */
    public function problem(string $layer, $raw): ?string
    {
        $overrides = LimitOverrides::parse($raw);
        if ($overrides === null) {
            return self::NOT_AN_OBJECT;
        }

        foreach ($overrides as $key => $value) {
            $key = (string) $key;
            if (!$this->catalog->has($key)) {
                return "limits: {$key} is not a known limit.";
            }
            if (!$this->catalog->get($key)->allows($layer)) {
                $name = self::LAYER_NAMES[$layer] ?? $layer;
                return "limits: {$key} cannot be set on {$name}.";
            }
            if (!is_int($value) && !is_float($value)) {
                return "limits: {$key} must be a number.";
            }
            $problem = $this->values->problem($key, $value);
            if ($problem !== null) {
                return "limits: {$problem}";
            }
        }

        return null;
    }
}
