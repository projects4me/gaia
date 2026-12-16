<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

/**
 * One GitHub REST call an operation makes, before it is authorized: method, path and JSON body. GitHubOperations builds
 * it once from the input, and both execute (GitHubApi::send) and preview (GitHubApi::preview) use it, so what a dry run
 * shows is what a run sends (Integrations D-010).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class GitHubRequest
{
    private string $method;
    private string $path;
    private ?array $body;

    /**
     * @param string $method
     * @param string $path Starting with /, its variable segments already encoded
     * @param array|null $body The JSON body, or null for none
     */
    public function __construct(string $method, string $path, ?array $body = null)
    {
        $this->method = $method;
        $this->path = $path;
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

    public function body(): ?array
    {
        return $this->body;
    }
}
