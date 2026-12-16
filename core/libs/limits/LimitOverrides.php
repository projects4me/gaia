<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * The `limits` field of a connection, workflow or workspace (Limits D-002): a JSON object of limit key => number,
 * stored as text, null when the record overrides nothing. This class reads it; {@see LimitOverrideValidator} checks it
 * before a save.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class LimitOverrides
{
    /**
     * The override map of a stored or submitted value, or null when it is not an object. Null and an empty string
     * read as no overrides.
     *
     * @param mixed $raw JSON text, a decoded object or array, or null
     * @return array|null key => raw value
     */
    public static function parse($raw): ?array
    {
        if ($raw === null || is_string($raw) && trim($raw) === '') {
            return [];
        }
        if (is_string($raw)) {
            $trimmed = ltrim($raw);
            // Only a JSON object is an override map; a list, a number or a string is not.
            if ($trimmed === '' || $trimmed[0] !== '{') {
                return null;
            }
            $raw = json_decode($raw, true);
            if (!is_array($raw)) {
                return null;
            }

            return $raw;
        }
        if (is_object($raw)) {
            return json_decode((string) json_encode($raw), true);
        }
        if (is_array($raw) && ($raw === [] || array_keys($raw) !== range(0, count($raw) - 1))) {
            return $raw;
        }

        return null;
    }

    /**
     * The override map a record holds; an unreadable value reads as no overrides, so a bad row never breaks a read.
     *
     * @param mixed $raw
     * @return array key => raw value
     */
    public static function read($raw): array
    {
        return self::parse($raw) ?? [];
    }

    /**
     * The text to store for an override map: null when it is empty.
     *
     * @param array $overrides
     * @return string|null
     */
    public static function encode(array $overrides): ?string
    {
        if ($overrides === []) {
            return null;
        }
        ksort($overrides);

        return (string) json_encode($overrides, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
