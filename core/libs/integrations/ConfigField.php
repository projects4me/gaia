<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * One configuration field a connection of a connector takes (Integrations D-001). A secret field is held encrypted on
 * the connection, never returned by the API and masked in logs (PP-014); the others are plain configuration.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConfigField
{
    public const TYPES = ['string', 'text', 'int', 'bool', 'url'];

    private string $name;
    private string $label;
    private string $type;
    private bool $required;
    private bool $secret;

    /**
     * @param string $name The field's key in the connection's configuration or credentials
     * @param string $label
     * @param string $type One of TYPES
     * @param bool $required
     * @param bool $secret Whether the value is a credential
     * @throws \InvalidArgumentException When the name is empty or the type unknown
     */
    public function __construct(string $name, string $label, string $type = 'string', bool $required = true, bool $secret = false)
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException('A configuration field name must be a letter followed by letters, digits or underscores; got ' . var_export($name, true) . '.');
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Configuration field {$name} has the unknown type " . var_export($type, true) . '.');
        }
        $this->name = $name;
        $this->label = $label;
        $this->type = $type;
        $this->required = $required;
        $this->secret = $secret;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }
}
