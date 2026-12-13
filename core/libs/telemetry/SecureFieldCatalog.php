<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

/**
 * The names of the fields that the model metadata marks `secure`, across all models.
 *
 * The metadata files are read on the first lookup only, once per process, so a log
 * entry without context never reads them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SecureFieldCatalog
{
    /**
     * @var string|null folder of the model metadata files, null when the names are given
     */
    private $folder;

    /**
     * @var array<string, true>|null lowercased secure field names, null until loaded
     */
    private $names = null;

    /**
     * @param string|null $folder folder of the model metadata files (app/metadata/model)
     */
    public function __construct(?string $folder = null)
    {
        $this->folder = $folder;
    }

    /**
     * A catalog with the given names, for tests and callers that know them.
     *
     * @param string[] $names
     * @return self
     */
    public static function fromNames(array $names): self
    {
        $catalog = new self();
        $catalog->names = [];
        foreach ($names as $name) {
            $catalog->names[strtolower((string) $name)] = true;
        }
        return $catalog;
    }

    /**
     * Whether some model marks a field of this name secure (case-insensitive).
     *
     * @param string $fieldName
     * @return bool
     */
    public function contains(string $fieldName): bool
    {
        if ($this->names === null) {
            $this->names = $this->load();
        }
        return isset($this->names[strtolower($fieldName)]);
    }

    /**
     * Reads the secure field names from the metadata folder.
     *
     * @return array<string, true>
     */
    private function load(): array
    {
        $names = [];
        if ($this->folder === null || !is_dir($this->folder)) {
            return $names;
        }
        foreach (glob($this->folder . '/*.php') ?: [] as $file) {
            foreach (self::readModels($file) as $model) {
                foreach ((is_array($model) ? ($model['fields'] ?? []) : []) as $fieldName => $field) {
                    if (is_array($field) && !empty($field['secure'])) {
                        $names[strtolower((string) ($field['name'] ?? $fieldName))] = true;
                    }
                }
            }
        }
        return $names;
    }

    /**
     * The models a metadata file defines, read in its own scope.
     *
     * @param string $file
     * @return array
     */
    private static function readModels(string $file): array
    {
        $models = (static function (string $path) {
            $models = [];
            return include $path;
        })($file);
        return is_array($models) ? $models : [];
    }
}
