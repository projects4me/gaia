<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * Adds `meta.limit` {unit, default, minimum, maximum, overridableBy, effective} to every Settings resource of a limit
 * in a JSON:API document, so the UI can show what the value means (Limits D-001). `effective` is the system value the
 * row gives; a resource without its `name` (narrowed by `fields`) is left as it is.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitSettingMeta
{
    private LimitResolver $resolver;

    public function __construct(LimitResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /**
     * @param array $document A JSON:API document
     * @return array
     */
    public function decorateDocument(array $document): array
    {
        foreach (['data', 'included'] as $section) {
            if (empty($document[$section]) || !is_array($document[$section])) {
                continue;
            }
            if (isset($document[$section]['attributes'])) {
                $document[$section] = $this->decorateResource($document[$section]);
                continue;
            }
            foreach ($document[$section] as $index => $resource) {
                if (is_array($resource)) {
                    $document[$section][$index] = $this->decorateResource($resource);
                }
            }
        }

        return $document;
    }

    /**
     * @param array $resource
     * @return array
     */
    public function decorateResource(array $resource): array
    {
        // List responses use the model alias ("Setting"), single-record responses the module ("setting").
        if (!isset($resource['type'], $resource['attributes']['name'])
            || strtolower((string) $resource['type']) !== 'setting') {
            return $resource;
        }

        $key = (string) $resource['attributes']['name'];
        $catalog = $this->resolver->catalog();
        if (!$catalog->has($key)) {
            return $resource;
        }

        $attributes = $resource['attributes'];
        $limit = $catalog->get($key)->describe();
        $limit['effective'] = array_key_exists('settingValue', $attributes)
            ? $this->resolver->systemValue($key, $attributes['settingValue'])
            : $this->resolver->effective($key);
        $resource['meta'] = array_merge(isset($resource['meta']) && is_array($resource['meta']) ? $resource['meta'] : [], ['limit' => $limit]);

        return $resource;
    }
}
