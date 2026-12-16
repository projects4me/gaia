<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * Resolves the effective value of a limit (PP-013, Limits D-001): the config default (documented value, or the
 * environment's) → the Settings row → the connector default → the workspace → the connection → the workflow → the job
 * kind. A layer counts only when the key allows it and its value is a number of the key's unit of at least the
 * minimum; the result is capped by the system maximum.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitResolver
{
    private LimitCatalog $catalog;
    private SystemLimitValues $systemValues;

    public function __construct(LimitCatalog $catalog, SystemLimitValues $systemValues)
    {
        $this->catalog = $catalog;
        $this->systemValues = $systemValues;
    }

    /**
     * A resolver over the configured catalog and the saved Settings.
     *
     * @return self
     */
    public static function fromConfig(): self
    {
        return new self(LimitCatalog::fromConfig(), new SystemLimitValues());
    }

    public function catalog(): LimitCatalog
    {
        return $this->catalog;
    }

    /**
     * The effective value of a limit for what is in play.
     *
     * @param string $key
     * @param LimitScope|null $scope Null for the system value
     * @return int|float
     * @throws UnknownLimit When the key is not in the catalog
     */
    public function effective(string $key, ?LimitScope $scope = null)
    {
        $systemValues = $this->systemValues->values();

        return $this->resolve($key, $systemValues[$key] ?? null, $scope ?? LimitScope::system());
    }

    /**
     * The system value a Settings row gives: its own value when valid, otherwise the config default, capped. Used to
     * show the effective value of a row just saved, without waiting for the cache.
     *
     * @param string $key
     * @param mixed $settingValue
     * @return int|float
     * @throws UnknownLimit When the key is not in the catalog
     */
    public function systemValue(string $key, $settingValue)
    {
        return $this->resolve($key, $settingValue, LimitScope::system());
    }

    /**
     * @param string $key
     * @param mixed $settingValue
     * @param LimitScope $scope
     * @return int|float
     */
    private function resolve(string $key, $settingValue, LimitScope $scope)
    {
        $definition = $this->catalog->get($key);
        $value = $definition->default();

        $saved = $definition->accept($settingValue);
        if ($saved !== null) {
            $value = $saved;
        }

        foreach (LimitScope::ORDER as $layer) {
            if (!$definition->allows($layer)) {
                continue;
            }
            $override = $definition->accept($scope->value($layer, $key));
            if ($override !== null) {
                $value = $override;
            }
        }

        return $definition->cap($value);
    }
}
