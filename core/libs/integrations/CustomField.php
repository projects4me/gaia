<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One site-specific field of a trigger's payload (ProvidesCustomFields, Integrations D-029), such as a Jira custom
 * field: its dot path relative to the payload (e.g. `issue.fields.customfield_10042.value`), the title the workflow
 * editor shows and its value type.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CustomField
{
    /**
     * The value types a custom field may have.
     */
    public const TYPES = ['string', 'number', 'boolean', 'array', 'any'];

    private string $path;
    private string $title;
    private string $type;

    /**
     * @param string $path  Dot path relative to the trigger payload: names of letters, digits, `_` and `-`
     * @param string $title What the editor shows for it
     * @param string $type  One of TYPES
     * @throws \InvalidArgumentException When the path is not a dot path, the title is empty or the type unknown
     */
    public function __construct(string $path, string $title, string $type = 'any')
    {
        if (!preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $path)) {
            throw new \InvalidArgumentException('A custom field path must be a dot path of names, got "' . $path . '".');
        }
        if (trim($title) === '') {
            throw new \InvalidArgumentException('A custom field needs a non-empty title.');
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('A custom field type must be one of ' . implode(', ', self::TYPES) . '.');
        }
        $this->path = $path;
        $this->title = $title;
        $this->type = $type;
    }

    /**
     * @return string
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return string
     */
    public function title(): string
    {
        return $this->title;
    }

    /**
     * @return string
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * @return array{path: string, title: string, type: string}
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'title' => $this->title, 'type' => $this->type];
    }
}
