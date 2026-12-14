<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Meta;

/**
 * The SQL a view model is created with: its metadata `viewSql`, with each `{{name}}` filled from the model's
 * `viewSettings` class (see ViewSettings). Values are written as whole numbers only, so a setting can never put
 * SQL into the view. A placeholder without a value, a value that is not a whole number, a malformed placeholder or
 * one in a view without settings stops the migration rather than create a view that reads wrong.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ViewSql
{
    /**
     * @param array $metadata The view model's metadata
     * @return string
     * @throws \InvalidArgumentException When the settings class or a placeholder's value is missing or wrong
     */
    public static function of(array $metadata): string
    {
        $sql = (string) ($metadata['viewSql'] ?? '');
        if (empty($metadata['viewSettings'])) {
            if (strpos($sql, '{{') !== false) {
                throw new \InvalidArgumentException('The view SQL has placeholders but no view settings class.');
            }

            return $sql;
        }

        $class = $metadata['viewSettings'];
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, ViewSettings::class)) {
            throw new \InvalidArgumentException('The view settings class must implement ' . ViewSettings::class . '.');
        }
        $values = (new $class())->values();

        $filled = preg_replace_callback('/\{\{(\w+)\}\}/', function (array $match) use ($values) {
            $value = $values[$match[1]] ?? null;
            if (!is_int($value)) {
                throw new \InvalidArgumentException("The view setting {$match[1]} has no whole-number value.");
            }

            return (string) $value;
        }, $sql);
        if (strpos($filled, '{{') !== false) {
            throw new \InvalidArgumentException('The view SQL has a placeholder that is not a {{name}}.');
        }

        return $filled;
    }
}
