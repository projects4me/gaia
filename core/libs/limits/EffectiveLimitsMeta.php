<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

/**
 * Adds `meta.effectiveLimits` {key => effective value} to every connection, workflow or workspace resource of a
 * JSON:API document (Limits D-002): the resolver's value for every key the record's layer may override, so the UI can
 * show it next to each override. Resources of other types pass through unchanged.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EffectiveLimitsMeta
{
    private LimitResolver $resolver;
    private RecordLimitScopes $scopes;

    public function __construct(LimitResolver $resolver, RecordLimitScopes $scopes)
    {
        $this->resolver = $resolver;
        $this->scopes = $scopes;
    }

    /**
     * Over the configured catalog, the saved Settings and the saved records.
     *
     * @return self
     */
    public static function fromConfig(): self
    {
        return new self(LimitResolver::fromConfig(), new RecordLimitScopes());
    }

    /**
     * Decorates a response document over the configured limits. The record is already saved when the response is
     * built, so a failure here is logged and the document goes out undecorated rather than turning a write into a 500.
     *
     * @param array $document A JSON:API document
     * @param string $type The resource type, e.g. workflow
     * @param string $layer The layer of that type's override
     * @return array
     */
    public static function addTo(array $document, string $type, string $layer): array
    {
        try {
            return self::fromConfig()->decorateDocument($document, $type, $layer);
        } catch (\Throwable $e) {
            error_log('Effective limits meta failed for ' . $type . ': ' . $e->getMessage());
            return $document;
        }
    }

    /**
     * @param array $document A JSON:API document
     * @param string $type The resource type, e.g. workflow (compared case-insensitively)
     * @param string $layer The layer of that type's override
     * @return array
     */
    public function decorateDocument(array $document, string $type, string $layer): array
    {
        $type = strtolower($type);
        $locations = [];
        foreach (['data', 'included'] as $section) {
            if (empty($document[$section]) || !is_array($document[$section])) {
                continue;
            }
            if (isset($document[$section]['type'])) {
                $locations[] = [$section, null];
                continue;
            }
            foreach ($document[$section] as $index => $resource) {
                if (is_array($resource)) {
                    $locations[] = [$section, $index];
                }
            }
        }

        $targets = [];
        foreach ($locations as $location) {
            $resource = $this->at($document, $location);
            if (isset($resource['type'], $resource['id']) && strtolower((string) $resource['type']) === $type) {
                $targets[] = $location;
            }
        }
        if ($targets === []) {
            return $document;
        }

        $scopes = $this->scopes->scopes($layer, array_map(function ($location) use ($document) {
            return (string) $this->at($document, $location)['id'];
        }, $targets));
        $keys = $this->keysFor($layer);

        foreach ($targets as [$section, $index]) {
            $resource = $index === null ? $document[$section] : $document[$section][$index];
            $scope = $scopes[(string) $resource['id']] ?? null;
            if ($scope === null) {
                continue;
            }
            $resource['meta'] = array_merge(
                isset($resource['meta']) && is_array($resource['meta']) ? $resource['meta'] : [],
                ['effectiveLimits' => $this->effective($keys, $scope)]
            );
            if ($index === null) {
                $document[$section] = $resource;
            } else {
                $document[$section][$index] = $resource;
            }
        }

        return $document;
    }

    /**
     * @param string[] $keys
     * @param LimitScope $scope
     * @return array key => effective value
     */
    private function effective(array $keys, LimitScope $scope): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->resolver->effective($key, $scope);
        }

        return $values;
    }

    /**
     * @param string $layer
     * @return string[] The catalog keys the layer may override
     */
    private function keysFor(string $layer): array
    {
        $keys = [];
        foreach ($this->resolver->catalog()->all() as $key => $definition) {
            if ($definition->allows($layer)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param array $document
     * @param array $location [section, index or null]
     * @return array
     */
    private function at(array $document, array $location): array
    {
        [$section, $index] = $location;

        return $index === null ? $document[$section] : $document[$section][$index];
    }
}
