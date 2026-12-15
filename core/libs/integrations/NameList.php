<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Checks the lists of names the connector descriptors take (auth types, scopes, business outcomes).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class NameList
{
    /**
     * The list's distinct values, in order.
     *
     * @param array $values
     * @param string $what What the list is, for the error message
     * @return string[]
     * @throws \InvalidArgumentException When a value is not a non-empty string
     */
    public static function of(array $values, string $what): array
    {
        $list = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("{$what} must be non-empty strings.");
            }
            $list[$value] = true;
        }

        return array_keys($list);
    }
}
