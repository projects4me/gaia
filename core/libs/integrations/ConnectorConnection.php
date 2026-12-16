<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a connector sees of a connection (Integrations D-001): its id, its plain configuration and its decrypted
 * credentials. The caller builds it from the stored connection, so a connector never reads a Gaia model. The
 * credentials never show in var_dump, print_r or exception traces of this object.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorConnection
{
    private string $id;
    private array $config;
    private array $secrets;

    /**
     * @param string $id The connection's id
     * @param array $config Plain configuration values by field name
     * @param array $secrets Decrypted credentials by field name
     */
    public function __construct(string $id, array $config = [], array $secrets = [])
    {
        $this->id = $id;
        $this->config = $config;
        $this->secrets = $secrets;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function config(string $name, $default = null)
    {
        return array_key_exists($name, $this->config) ? $this->config[$name] : $default;
    }

    /**
     * A credential, or null when the connection has none of that name.
     *
     * @param string $name
     * @return string|null
     */
    public function secret(string $name): ?string
    {
        return isset($this->secrets[$name]) ? (string) $this->secrets[$name] : null;
    }

    /**
     * The connection's credential values, for masking them wherever they could show (RequestPreview, DeliveryText).
     *
     * @return string[]
     */
    public function secretValues(): array
    {
        return array_values(array_map('strval', $this->secrets));
    }

    /**
     * Keeps the credentials out of dumps and logs.
     *
     * @return array
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'config' => $this->config, 'secrets' => array_fill_keys(array_keys($this->secrets), '***')];
    }

    /**
     * A connection is never serialized, so its credentials cannot reach a payload or cache.
     *
     * @return array
     * @throws \LogicException Always
     */
    public function __serialize(): array
    {
        throw new \LogicException('A connector connection holds credentials and cannot be serialized.');
    }
}
