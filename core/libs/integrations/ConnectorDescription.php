<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a connector is (Integrations D-001): its key and version (the pair the registry resolves), its display name,
 * the auth types a connection may use, the configuration fields a connection takes and the scopes it needs.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorDescription
{
    /**
     * A connector key: lower case letters, digits, dots, dashes and underscores, starting with a letter.
     */
    public const KEY_PATTERN = '/^[a-z][a-z0-9._-]*$/';

    private string $key;
    private string $name;
    private string $version;

    /**
     * @var string[]
     */
    private array $authTypes;

    /**
     * @var ConfigField[] Keyed by field name
     */
    private array $configFields = [];

    /**
     * @var string[]
     */
    private array $requiredScopes;

    /**
     * @param string $key
     * @param string $name
     * @param string $version
     * @param string[] $authTypes At least one, e.g. github_app, oauth2, api_token
     * @param ConfigField[] $configFields
     * @param string[] $requiredScopes
     * @throws \InvalidArgumentException When a value is not valid
     */
    public function __construct(string $key, string $name, string $version, array $authTypes, array $configFields = [], array $requiredScopes = [])
    {
        if (!preg_match(self::KEY_PATTERN, $key)) {
            throw new \InvalidArgumentException('Invalid connector key ' . var_export($key, true) . '.');
        }
        if (trim($version) === '') {
            throw new \InvalidArgumentException("Connector {$key} has no version.");
        }
        $this->key = $key;
        $this->name = $name;
        $this->version = $version;
        $this->authTypes = NameList::of($authTypes, "Connector {$key} auth types");
        if ($this->authTypes === []) {
            throw new \InvalidArgumentException("Connector {$key} declares no auth type.");
        }
        foreach ($configFields as $field) {
            if (!$field instanceof ConfigField) {
                throw new \InvalidArgumentException("Connector {$key} configuration fields must be ConfigField objects.");
            }
            if (isset($this->configFields[$field->name()])) {
                throw new \InvalidArgumentException("Connector {$key} declares configuration field {$field->name()} twice.");
            }
            $this->configFields[$field->name()] = $field;
        }
        $this->requiredScopes = NameList::of($requiredScopes, "Connector {$key} required scopes");
    }

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * @return string[]
     */
    public function authTypes(): array
    {
        return $this->authTypes;
    }

    /**
     * @return ConfigField[] Keyed by field name
     */
    public function configFields(): array
    {
        return $this->configFields;
    }

    /**
     * The names of the configuration fields that hold credentials.
     *
     * @return string[]
     */
    public function secretFieldNames(): array
    {
        $names = [];
        foreach ($this->configFields as $name => $field) {
            if ($field->isSecret()) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return string[]
     */
    public function requiredScopes(): array
    {
        return $this->requiredScopes;
    }
}
