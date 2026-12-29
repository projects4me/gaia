<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\FieldOption;

/**
 * The choices of the Asana operations' input fields (ProvidesFieldOptions, Integrations D-022, D-025): `projectGid`
 * lists the projects of the connection's workspace; `sectionGid` and `sectionName` list the sections of the project
 * in the context, else of the connection's default project. Without a project (or, for projects, a workspace) there
 * is nothing to list: the answer is empty, not an error. Asana's pages are followed up to MAX_PAGES; a longer listing is
 * cut there (2000 choices), which is known and accepted.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsanaFieldOptions
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 20;

    private AsanaApi $api;

    public function __construct(AsanaApi $api)
    {
        $this->api = $api;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $field projectGid, sectionGid or sectionName
     * @param array<string, mixed> $context The values of the fields the marker depends on
     * @return FieldOption[]
     * @throws ConnectorError When the field has no choices, a gid is not valid or Asana refused the call
     */
    public function of(ConnectorConnection $connection, string $field, array $context): array
    {
        switch ($field) {
            case 'projectGid':
                return $this->projects($connection);
            case 'sectionGid':
                return $this->sections($connection, $context, false);
            case 'sectionName':
                return $this->sections($connection, $context, true);
            default:
                throw ConnectorError::nonRetryable('The Asana connector lists no choices for ' . var_export($field, true) . '.');
        }
    }

    /**
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function projects(ConnectorConnection $connection): array
    {
        $workspace = $this->gid($connection->config(AsanaConnector::FIELD_WORKSPACE_GID), "The connection's workspaceGid");
        if ($workspace === null) {
            return [];
        }

        return $this->options('/projects', ['workspace' => $workspace, 'archived' => false], $connection, 'Reading the projects of the Asana workspace ' . $workspace, false);
    }

    /**
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function sections(ConnectorConnection $connection, array $context, bool $byName): array
    {
        $project = $this->gid($context['projectGid'] ?? null, 'projectGid')
            ?? $this->gid($connection->config(AsanaConnector::FIELD_PROJECT_GID), "The connection's projectGid");
        if ($project === null) {
            return [];
        }

        return $this->options("/projects/{$project}/sections", [], $connection, "Reading the sections of the Asana project {$project}", $byName);
    }

    /**
     * Every page of a listing as options, a name once when it repeats (ignoring case, as move_to_section matches) and values are the names.
     *
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function options(string $path, array $query, ConnectorConnection $connection, string $what, bool $byName): array
    {
        $options = [];
        $seen = [];
        $offset = null;
        $pages = 0;
        do {
            $page = $query + ['opt_fields' => 'name', 'limit' => self::PAGE_SIZE] + ($offset !== null ? ['offset' => $offset] : []);
            $listing = $this->api->send('GET', $path, $connection, $page);
            if (!$listing->isSuccess()) {
                throw $this->api->failure($listing, $what);
            }
            foreach ($listing->data() as $item) {
                if (!is_array($item) || !is_string($item['gid'] ?? null) || !is_string($item['name'] ?? null)) {
                    continue;
                }
                $name = trim($item['name']);
                $value = $byName ? $name : $item['gid'];
                $key = $byName ? mb_strtolower($value) : $value;
                if ($name === '' || trim($value) === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $options[] = new FieldOption($value, $name);
            }
            $next = $listing->body()['next_page'] ?? null;
            $offset = is_array($next) && is_string($next['offset'] ?? null) && $next['offset'] !== '' ? $next['offset'] : null;
        } while ($offset !== null && ++$pages < self::MAX_PAGES);

        return $options;
    }

    /**
     * A gid, or null when the value is unset or empty.
     *
     * @param mixed $value
     * @throws ConnectorError When it is set and is not a gid
     */
    private function gid($value, string $what): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!AsanaOperations::isGid($value)) {
            throw ConnectorError::nonRetryable("{$what} must be an Asana gid (digits).");
        }

        return $value;
    }
}
