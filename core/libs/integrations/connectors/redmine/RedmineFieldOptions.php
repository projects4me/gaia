<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\FieldOption;

/**
 * Reads the values a Redmine instance accepts for the input fields the Redmine operations mark with x-options
 * (Integrations D-024, D-025): the projects the API key can see (value: the identifier), the trackers of the project in
 * context (value: the tracker id; the connection's project when none is in context, else the trackers of the
 * instance) and the issue statuses (value: the status id). Reads only; the project list pages through
 * /projects.json.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RedmineFieldOptions
{
    private const PAGE_SIZE = 100;

    /**
     * The most pages read for one list, so an instance with an unexpectedly large list cannot hold a call open.
     */
    private const MAX_PAGES = 10;

    private RedmineApi $api;

    public function __construct(RedmineApi $api)
    {
        $this->api = $api;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $field project, trackerId or statusId
     * @param array<string, mixed> $context The project, for trackerId
     * @return FieldOption[] In the order Redmine lists them, without repeats
     * @throws ConnectorError Non-retryable for a field the connector has no choices for; Redmine's failure class otherwise
     */
    public function options(ConnectorConnection $connection, string $field, array $context): array
    {
        switch ($field) {
            case 'project':
                return $this->projects($connection);
            case 'trackerId':
                $project = is_string($context['project'] ?? null) ? trim($context['project']) : '';

                return $this->trackers($connection, $project !== '' ? $project : $connection->config(RedmineConnector::FIELD_PROJECT));
            case 'statusId':
                return self::build($this->named($this->read($connection, '/issue_statuses.json', [], 'Reading the Redmine issue statuses')->member('issue_statuses')));
            default:
                throw ConnectorError::nonRetryable('The Redmine connector has no choices for ' . var_export($field, true) . '.');
        }
    }

    /**
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function projects(ConnectorConnection $connection): array
    {
        $items = [];
        for ($page = 0, $offset = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->read($connection, '/projects.json', ['limit' => self::PAGE_SIZE, 'offset' => $offset], 'Reading the Redmine projects');
            $projects = array_values(array_filter($response->member('projects'), 'is_array'));
            foreach ($projects as $project) {
                $identifier = (string) ($project['identifier'] ?? '');
                $name = trim((string) ($project['name'] ?? ''));
                $items[] = [$identifier, $name === '' || $name === $identifier ? $identifier : "{$identifier} — {$name}"];
            }
            $offset += count($projects);
            if ($projects === [] || $offset >= (int) ($response->body()['total_count'] ?? 0)) {
                break;
            }
        }

        return self::build($items);
    }

    /**
     * @param mixed $project The project id or identifier; without a valid one the instance's trackers are listed
     * @return FieldOption[]
     * @throws ConnectorError
     */
    private function trackers(ConnectorConnection $connection, $project): array
    {
        $project = is_string($project) ? trim($project) : '';
        if ($project !== '' && RedmineOperations::isProject($project)) {
            $response = $this->read($connection, '/projects/' . rawurlencode($project) . '.json', ['include' => 'trackers'], 'Reading the Redmine project trackers');

            return self::build($this->named($response->member('project')['trackers'] ?? []));
        }

        return self::build($this->named($this->read($connection, '/trackers.json', [], 'Reading the Redmine trackers')->member('trackers')));
    }

    /**
     * @param array $query
     * @throws ConnectorError
     */
    private function read(ConnectorConnection $connection, string $path, array $query, string $what): RedmineResponse
    {
        $response = $this->api->send('GET', $path, $connection, $query);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, $what);
        }

        return $response;
    }

    /**
     * Id and name pairs of a list of objects.
     *
     * @param mixed $entries
     * @return array<int, array{0: string, 1: string}>
     */
    private function named($entries): array
    {
        $items = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && isset($entry['id']) && is_scalar($entry['id'])) {
                $items[] = [(string) $entry['id'], (string) ($entry['name'] ?? '')];
            }
        }

        return $items;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $items value and label pairs
     * @return FieldOption[]
     */
    private static function build(array $items): array
    {
        $options = [];
        foreach ($items as [$value, $label]) {
            $value = trim($value);
            if ($value === '' || isset($options[$value])) {
                continue;
            }
            $label = trim($label);
            $options[$value] = new FieldOption($value, $label === '' ? $value : $label);
        }

        return array_values($options);
    }
}
