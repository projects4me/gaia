<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

/**
 * One Asana REST call an operation makes, before it is authenticated: method, path, its own query parameters and an
 * optional JSON body. AsanaOperations builds it once from the input, and both execute (AsanaApi::sendRequest) and
 * preview (AsanaApi::preview) use it, so what a dry run shows is what a run sends (Integrations D-010). The personal
 * access token is added by AsanaApi, as a Bearer header.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class AsanaRequest
{
    private string $method;
    private string $path;
    private array $query;
    private ?array $body;

    /**
     * @param string $method
     * @param string $path Starting with /, its variable segments already encoded
     * @param array $query Query parameters by name, without the credentials
     * @param array|null $body The JSON body, or null for none
     */
    public function __construct(string $method, string $path, array $query = [], ?array $body = null)
    {
        $this->method = $method;
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(): array
    {
        return $this->query;
    }

    public function body(): ?array
    {
        return $this->body;
    }
}
