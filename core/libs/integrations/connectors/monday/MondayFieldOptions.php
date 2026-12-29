<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\FieldOption;

/**
 * The choices for the group, status column and status label inputs of the monday.com operations (Integrations D-023),
 * read from the connection's board (the connection's default board, or the `boardId` in context when it is sent): its
 * groups, its status-type columns and the labels of one status column, in the order monday.com lists them.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MondayFieldOptions
{
    private const BOARD_QUERY = 'query ($ids: [ID!]) { boards (ids: $ids) { id groups { id title }'
        . ' columns { id title type settings_str } } }';

    private MondayApi $api;

    public function __construct(MondayApi $api)
    {
        $this->api = $api;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $field MondayConnector::FIELD_GROUP_ID, FIELD_COLUMN_ID or FIELD_STATUS
     * @param array<string, mixed> $context The column chosen so far, for the status field (and the board, when sent)
     * @return FieldOption[]
     * @throws ConnectorError
     */
    public function options(ConnectorConnection $connection, string $field, array $context): array
    {
        if (!in_array($field, [MondayConnector::FIELD_GROUP_ID, MondayConnector::FIELD_COLUMN_ID, MondayConnector::FIELD_STATUS], true)) {
            throw ConnectorError::nonRetryable('The monday.com connector has no choices for ' . var_export($field, true) . '.');
        }
        $board = $this->board($connection, $context);
        if ($field === MondayConnector::FIELD_GROUP_ID) {
            return $this->groups($board);
        }
        if ($field === MondayConnector::FIELD_COLUMN_ID) {
            return $this->statusColumns($board);
        }

        return $this->labels($board, $this->statusColumn($connection, $context));
    }

    /**
     * @return array The board as monday.com answers it
     * @throws ConnectorError When there is no board, it cannot be read or it is not found
     */
    private function board(ConnectorConnection $connection, array $context): array
    {
        $id = $context['boardId'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            $id = $connection->config(MondayConnector::FIELD_BOARD_ID);
        }
        $id = is_string($id) ? trim($id) : '';
        if ($id === '') {
            throw ConnectorError::nonRetryable('No monday.com board: set a default board on the connection to list its choices.');
        }
        if (!MondayOperations::isId($id)) {
            throw ConnectorError::nonRetryable('The monday.com board id is digits.');
        }
        $response = $this->api->sendRequest(new MondayRequest(self::BOARD_QUERY, ['ids' => [$id]]), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Reading the monday.com board {$id}");
        }
        $boards = $response->data()['boards'] ?? [];
        if (!is_array($boards) || !is_array($boards[0] ?? null)) {
            throw ConnectorError::nonRetryable("The monday.com board {$id} was not found or the token cannot read it.");
        }

        return $boards[0];
    }

    /**
     * @return FieldOption[]
     */
    private function groups(array $board): array
    {
        return $this->optionsOf((array) ($board['groups'] ?? []), function (array $group): ?FieldOption {
            return $this->option($group['id'] ?? null, $group['title'] ?? null);
        });
    }

    /**
     * @return FieldOption[]
     */
    private function statusColumns(array $board): array
    {
        return $this->optionsOf($this->columns($board, true), function (array $column): ?FieldOption {
            return $this->option($column['id'] ?? null, $column['title'] ?? null);
        });
    }

    /**
     * The labels of a status column, by their text; a column that is not on the board, is not a status column or has
     * no labels lists nothing.
     *
     * @return FieldOption[]
     */
    private function labels(array $board, string $column): array
    {
        if ($column === '') {
            return [];
        }
        foreach ($this->columns($board, true) as $candidate) {
            if (($candidate['id'] ?? null) !== $column) {
                continue;
            }
            $settings = json_decode((string) ($candidate['settings_str'] ?? ''), true);
            $labels = is_array($settings) && is_array($settings['labels'] ?? null) ? $settings['labels'] : [];
            $options = [];
            foreach ($labels as $label) {
                $option = $this->option($label, $label);
                if ($option !== null) {
                    $options[$option->value()] = $option;
                }
            }

            return array_values($options);
        }

        return [];
    }

    /**
     * The column in context, else the connection's status column ("falling back" when the input is empty).
     */
    private function statusColumn(ConnectorConnection $connection, array $context): string
    {
        $column = $context[MondayConnector::FIELD_COLUMN_ID] ?? null;
        if (!is_string($column) || trim($column) === '') {
            $column = $connection->config(MondayConnector::FIELD_STATUS_COLUMN_ID);
        }

        return is_string($column) ? trim($column) : '';
    }

    /**
     * @return array[]
     */
    private function columns(array $board, bool $statusOnly): array
    {
        $columns = array_filter((array) ($board['columns'] ?? []), 'is_array');

        return array_values(array_filter($columns, function (array $column) use ($statusOnly): bool {
            return !$statusOnly || ($column['type'] ?? null) === 'status';
        }));
    }

    /**
     * @param array $items
     * @param callable $make
     * @return FieldOption[]
     */
    private function optionsOf(array $items, callable $make): array
    {
        $options = [];
        foreach ($items as $item) {
            $option = is_array($item) ? $make($item) : null;
            if ($option !== null) {
                $options[$option->value()] = $option;
            }
        }

        return array_values($options);
    }

    /**
     * @param mixed $value
     * @param mixed $label
     */
    private function option($value, $label): ?FieldOption
    {
        $value = is_string($value) ? $value : null;
        $label = is_string($label) && trim($label) !== '' ? $label : $value;
        if ($value === null || trim($value) === '' || $value !== trim($value) || $label === null) {
            return null;
        }

        return new FieldOption($value, $label);
    }
}
