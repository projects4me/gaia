<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

/**
 * One monday.com GraphQL call an operation makes, before it is authenticated: the query text and its variables.
 * MondayOperations builds it once from the input, and both execute (MondayApi::sendRequest) and preview
 * (MondayApi::preview) use it, so what a dry run shows is what a run sends (Integrations D-010). The API token is
 * added by MondayApi, as the Authorization header.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class MondayRequest
{
    private string $query;
    private array $variables;

    /**
     * @param string $query The GraphQL document
     * @param array $variables Variables by name; values are never spliced into the query text
     */
    public function __construct(string $query, array $variables = [])
    {
        $this->query = $query;
        $this->variables = $variables;
    }

    public function query(): string
    {
        return $this->query;
    }

    public function variables(): array
    {
        return $this->variables;
    }

    /**
     * The JSON body monday.com takes.
     */
    public function body(): array
    {
        return ['query' => $this->query, 'variables' => (object) $this->variables];
    }
}
