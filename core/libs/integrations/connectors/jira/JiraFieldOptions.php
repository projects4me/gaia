<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\FieldOption;

/**
 * Reads the values a Jira site accepts for the input fields the Jira operations mark with x-options (Integrations
 * D-020, D-025): the projects the account can create issues in (value: the project key), the issue types of a
 * project (value: the type name; the site's issue types when there is no project, D-030), the site's priorities and
 * statuses (value: the name). The values are what the
 * operations take, so a flow built before the choices existed keeps working. Reads only; each list is one or more GET
 * calls through JiraApi.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraFieldOptions
{
    private const PAGE_SIZE = 100;

    /**
     * The most pages read for one list, so a site with an unexpectedly large list cannot hold a call open.
     */
    private const MAX_PAGES = 10;

    private JiraApi $api;

    public function __construct(JiraApi $api)
    {
        $this->api = $api;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $field project, issueType, priority or status
     * @param array<string, mixed> $context The project, for issueType (the connection's default project when absent or
     *                                      blank; the site's issue types without either)
     * @return FieldOption[] In the order Jira lists them, without repeats
     * @throws ConnectorError Non-retryable for a field the connector has no choices for; Jira's failure class otherwise
     */
    public function options(ConnectorConnection $connection, string $field, array $context): array
    {
        switch ($field) {
            case 'project':
                return $this->projects($connection);
            case 'issueType':
                $project = self::blank($context['project'] ?? null) ? $connection->config(JiraConnector::FIELD_PROJECT_KEY) : $context['project'];

                return self::blank($project)
                    ? $this->named($connection, '/rest/api/3/issuetype', 'Reading the Jira issue types')
                    : $this->issueTypes($connection, $project);
            case 'priority':
                return $this->named($connection, '/rest/api/3/priority', 'Reading the Jira priorities');
            case 'status':
                return $this->named($connection, '/rest/api/3/status', 'Reading the Jira statuses');
            default:
                throw ConnectorError::nonRetryable('The Jira connector has no choices for ' . var_export($field, true) . '.');
        }
    }

    /**
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function projects(ConnectorConnection $connection): array
    {
        $items = [];
        for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->read($connection, '/rest/api/3/project/search?action=create&orderBy=key&maxResults=' . self::PAGE_SIZE . '&startAt=' . $start, 'Reading the Jira projects');
            $values = array_values(array_filter((array) ($body['values'] ?? []), 'is_array'));
            foreach ($values as $project) {
                $items[] = [(string) ($project['key'] ?? ''), (string) ($project['name'] ?? '')];
            }
            if ($values === [] || ($body['isLast'] ?? true) !== false) {
                break;
            }
            $start += count($values);
        }

        return self::build($items, true);
    }

    /**
     * @param mixed $project The project key; one that is not a valid key lists nothing
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function issueTypes(ConnectorConnection $connection, $project): array
    {
        if (!is_string($project) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{1,99}\z/D', trim($project))) {
            return [];
        }
        $items = [];
        for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->read($connection, '/rest/api/3/issue/createmeta/' . rawurlencode(strtoupper(trim($project))) . '/issuetypes?maxResults=' . self::PAGE_SIZE . '&startAt=' . $start, 'Reading the Jira issue types');
            $types = array_values(array_filter((array) ($body['issueTypes'] ?? $body['values'] ?? []), 'is_array'));
            foreach ($types as $type) {
                $items[] = [(string) ($type['name'] ?? ''), (string) ($type['name'] ?? '')];
            }
            $start += count($types);
            $last = isset($body['isLast']) ? $body['isLast'] !== false : $start >= (int) ($body['total'] ?? 0);
            if ($types === [] || $last) {
                break;
            }
        }

        return self::build($items, false);
    }

    /**
     * @param mixed $value
     * @return bool Whether the value holds no project: absent, or a string of only white space
     */
    private static function blank($value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * A list of objects with a name, which Jira answers as a plain array.
     *
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function named(ConnectorConnection $connection, string $path, string $what): array
    {
        $items = [];
        foreach ($this->read($connection, $path, $what) as $entry) {
            if (is_array($entry)) {
                $items[] = [(string) ($entry['name'] ?? ''), (string) ($entry['name'] ?? '')];
            }
        }

        return self::build($items, false);
    }

    /**
     * @return array The decoded body
     * @throws ConnectorError
     */
    private function read(ConnectorConnection $connection, string $path, string $what): array
    {
        $response = $this->api->send('GET', $path, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, $what);
        }

        return $response->body();
    }

    /**
     * @param array<int, array{0: string, 1: string}> $items value and name pairs
     * @param bool $labelWithValue Show "KEY — Name" rather than the name alone
     * @return FieldOption[]
     */
    private static function build(array $items, bool $labelWithValue): array
    {
        $options = [];
        foreach ($items as [$value, $name]) {
            $value = trim($value);
            if ($value === '' || isset($options[$value])) {
                continue;
            }
            $name = trim($name);
            $label = $name === '' ? $value : ($labelWithValue && $name !== $value ? "{$value} — {$name}" : $name);
            $options[$value] = new FieldOption($value, $label);
        }

        return array_values($options);
    }
}
