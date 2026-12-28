<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the monday.com connector's operations: create an item, change its columns, set its status, add an update (a
 * comment) and read it. Each operation's GraphQL call is built once by request(), which both running it and
 * previewing it use (Integrations D-010); values travel as GraphQL variables, never in the query text. The item an
 * operation targets is the input's remoteId, which the link supplies (D-014).
 *
 * - The board is the input's `boardId`, else the connection's default board; create_item, update_item and set_status
 *   need one (monday.com changes column values per board).
 * - set_status writes a label into the status column: the input's `columnId`, else the connection's status column.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MondayOperations
{
    private const ID_PATTERN = '/^[0-9]{1,20}\z/D';
    private const COLUMN_PATTERN = '/^[A-Za-z0-9_]{1,255}\z/D';
    private const GROUP_PATTERN = '/^[A-Za-z0-9_\-]{1,255}\z/D';
    private const MAX_NAME = 255;
    private const MAX_UPDATE = 65536;
    private const MAX_LABEL = 255;

    private MondayApi $api;

    public function __construct(MondayApi $api)
    {
        $this->api = $api;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of MondayConnector's OP_ constants
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection): MondayRequest
    {
        switch ($operation) {
            case MondayConnector::OP_CREATE_ITEM:
                return $this->createRequest($input, $connection);
            case MondayConnector::OP_UPDATE_ITEM:
                return $this->updateRequest($input, $connection);
            case MondayConnector::OP_SET_STATUS:
                return $this->statusRequest($input, $connection);
            case MondayConnector::OP_ADD_UPDATE:
                return $this->updateTextRequest($input);
            case MondayConnector::OP_GET_ITEM:
                return $this->getRequest($input);
            default:
                throw ConnectorError::nonRetryable('The monday.com connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * create_item.
     *
     * @return OperationResult {remoteId, remoteUrl}
     * @throws ConnectorError
     */
    public function createItem(array $input, ConnectorConnection $connection): OperationResult
    {
        $data = $this->run($this->createRequest($input, $connection), $connection, 'Creating the monday.com item');
        $item = is_array($data['create_item'] ?? null) ? $data['create_item'] : [];
        $id = self::scalarId($item['id'] ?? null);
        if ($id === null) {
            throw ConnectorError::nonRetryable('monday.com created an item but did not answer with its id.');
        }

        return OperationResult::success(['remoteId' => $id, 'remoteUrl' => (string) ($item['url'] ?? '')]);
    }

    /**
     * update_item: change_multiple_column_values.
     *
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function updateItem(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->run($this->updateRequest($input, $connection), $connection, "Updating the monday.com item {$input['remoteId']}");

        return OperationResult::success(['remoteId' => (string) $input['remoteId']]);
    }

    /**
     * set_status.
     *
     * @return OperationResult {remoteId, status}
     * @throws ConnectorError
     */
    public function setStatus(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->run($this->statusRequest($input, $connection), $connection, "Setting the status of the monday.com item {$input['remoteId']}");

        return OperationResult::success(['remoteId' => (string) $input['remoteId'], 'status' => (string) $input['status']]);
    }

    /**
     * add_update: create_update.
     *
     * @return OperationResult {id, remoteId}
     * @throws ConnectorError
     */
    public function addUpdate(array $input, ConnectorConnection $connection): OperationResult
    {
        $data = $this->run($this->updateTextRequest($input), $connection, "Commenting on the monday.com item {$input['remoteId']}");
        $update = is_array($data['create_update'] ?? null) ? $data['create_update'] : [];
        $id = self::scalarId($update['id'] ?? null);
        if ($id === null) {
            throw ConnectorError::nonRetryable("monday.com answered without an id for the update on {$input['remoteId']}.");
        }

        return OperationResult::success(['id' => $id, 'remoteId' => (string) $input['remoteId']]);
    }

    /**
     * get_item.
     *
     * @return OperationResult {id, name, state, url, boardId, groupId, columnValues} (the text of each column by id)
     * @throws ConnectorError
     */
    public function getItem(array $input, ConnectorConnection $connection): OperationResult
    {
        $data = $this->run($this->getRequest($input), $connection, "Reading the monday.com item {$input['remoteId']}");
        $item = is_array($data['items'] ?? null) && is_array($data['items'][0] ?? null) ? $data['items'][0] : null;
        if ($item === null) {
            throw ConnectorError::nonRetryable("The monday.com item {$input['remoteId']} was not found or the token cannot read it.");
        }
        $columns = [];
        foreach ((array) ($item['column_values'] ?? []) as $column) {
            if (is_array($column) && is_string($column['id'] ?? null)) {
                $columns[$column['id']] = is_string($column['text'] ?? null) ? $column['text'] : '';
            }
        }

        return OperationResult::success([
            'id' => (string) self::scalarId($item['id'] ?? null),
            'name' => (string) ($item['name'] ?? ''),
            'state' => (string) ($item['state'] ?? ''),
            'url' => (string) ($item['url'] ?? ''),
            'boardId' => (string) self::scalarId(is_array($item['board'] ?? null) ? ($item['board']['id'] ?? null) : null),
            'groupId' => is_array($item['group'] ?? null) ? (string) ($item['group']['id'] ?? '') : '',
            'columnValues' => (object) $columns,
        ]);
    }

    /**
     * Whether a value is a monday.com id (digits), for the connector's config checks.
     */
    public static function isId($value): bool
    {
        return is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * Whether a value is a column id (letters, digits and underscores).
     */
    public static function isColumnId($value): bool
    {
        return is_string($value) && preg_match(self::COLUMN_PATTERN, $value) === 1;
    }

    /**
     * Send a request and return its data, or throw its failure.
     *
     * @throws ConnectorError
     */
    private function run(MondayRequest $request, ConnectorConnection $connection, string $what): array
    {
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, $what);
        }

        return $response->data();
    }

    /**
     * @throws ConnectorError
     */
    private function createRequest(array $input, ConnectorConnection $connection): MondayRequest
    {
        $name = $this->name($input);
        $variables = ['board' => $this->boardId($input, $connection), 'name' => $name];
        $group = $input['groupId'] ?? null;
        if ($group !== null && $group !== '') {
            if (!is_string($group) || preg_match(self::GROUP_PATTERN, $group) !== 1) {
                throw ConnectorError::nonRetryable('groupId must be a monday.com group id.');
            }
            $variables['group'] = $group;
        }
        $values = $this->columnValues($input);
        if ($values !== null) {
            $variables['values'] = $values;
        }
        $query = 'mutation ($board: ID!, $name: String!, $group: String, $values: JSON) {'
            . ' create_item (board_id: $board, item_name: $name, group_id: $group, column_values: $values) { id url } }';

        return new MondayRequest($query, $variables);
    }

    /**
     * @throws ConnectorError
     */
    private function updateRequest(array $input, ConnectorConnection $connection): MondayRequest
    {
        $id = $this->itemId($input, 'update_item');
        $encoded = $this->columnValues($input);
        $values = $encoded !== null ? json_decode($encoded, true) : [];
        if (array_key_exists('name', $input)) {
            $values['name'] = $this->name($input);
        }
        if ($values === []) {
            throw ConnectorError::nonRetryable('update_item needs a name or columnValues.');
        }
        $query = 'mutation ($board: ID!, $item: ID!, $values: JSON!) {'
            . ' change_multiple_column_values (board_id: $board, item_id: $item, column_values: $values) { id } }';

        return new MondayRequest($query, [
            'board' => $this->boardId($input, $connection),
            'item' => $id,
            'values' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @throws ConnectorError
     */
    private function statusRequest(array $input, ConnectorConnection $connection): MondayRequest
    {
        $id = $this->itemId($input, 'set_status');
        $status = $input['status'] ?? null;
        if (!is_string($status) || trim($status) === '' || mb_strlen($status) > self::MAX_LABEL) {
            throw ConnectorError::nonRetryable('set_status: status is required, 1 to ' . self::MAX_LABEL . ' characters (the label).');
        }
        $column = $input['columnId'] ?? null;
        if ($column === null || $column === '') {
            $column = $connection->config(MondayConnector::FIELD_STATUS_COLUMN_ID);
        }
        if (!self::isColumnId($column)) {
            throw ConnectorError::nonRetryable('set_status needs a columnId in the input or a status column id on the connection.');
        }
        $query = 'mutation ($board: ID!, $item: ID!, $values: JSON!) {'
            . ' change_multiple_column_values (board_id: $board, item_id: $item, column_values: $values) { id } }';

        return new MondayRequest($query, [
            'board' => $this->boardId($input, $connection),
            'item' => $id,
            'values' => json_encode([$column => ['label' => $status]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * @throws ConnectorError
     */
    private function updateTextRequest(array $input): MondayRequest
    {
        $id = $this->itemId($input, 'add_update');
        $text = $input['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_UPDATE) {
            throw ConnectorError::nonRetryable('add_update: text is required, 1 to ' . self::MAX_UPDATE . ' characters.');
        }

        return new MondayRequest(
            'mutation ($item: ID!, $body: String!) { create_update (item_id: $item, body: $body) { id } }',
            ['item' => $id, 'body' => $text]
        );
    }

    /**
     * @throws ConnectorError
     */
    private function getRequest(array $input): MondayRequest
    {
        $id = $this->itemId($input, 'get_item');
        $query = 'query ($ids: [ID!]) { items (ids: $ids) { id name state url board { id } group { id }'
            . ' column_values { id text } } }';

        return new MondayRequest($query, ['ids' => [$id]]);
    }

    /**
     * @throws ConnectorError Non-retryable when the target item is missing or is not a monday.com id
     */
    private function itemId(array $input, string $operation): string
    {
        $id = $input[OperationLink::REMOTE_ID] ?? null;
        if (!self::isId($id)) {
            throw ConnectorError::nonRetryable("{$operation}: remoteId must be a monday.com item id (digits).");
        }

        return $id;
    }

    /**
     * The board: the input's, else the connection's default.
     *
     * @throws ConnectorError
     */
    private function boardId(array $input, ConnectorConnection $connection): string
    {
        $board = $input['boardId'] ?? null;
        if ($board !== null && $board !== '') {
            if (!self::isId($board)) {
                throw ConnectorError::nonRetryable('boardId must be a monday.com board id (digits).');
            }

            return $board;
        }
        $default = $connection->config(MondayConnector::FIELD_BOARD_ID);
        if ($default === null || (is_string($default) && trim($default) === '')) {
            throw ConnectorError::nonRetryable('No monday.com board: set boardId in the input or a default board on the connection.');
        }
        if (!self::isId($default)) {
            throw ConnectorError::nonRetryable("The connection's boardId is not a valid monday.com board id (digits).");
        }

        return $default;
    }

    /**
     * @throws ConnectorError
     */
    private function name(array $input): string
    {
        $name = $input['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > self::MAX_NAME) {
            throw ConnectorError::nonRetryable('name must be 1 to ' . self::MAX_NAME . ' characters.');
        }

        return $name;
    }

    /**
     * The `columnValues` input (an object of column id to value) as the JSON text monday.com takes; null when absent.
     *
     * @throws ConnectorError
     */
    private function columnValues(array $input): ?string
    {
        if (!isset($input['columnValues']) || $input['columnValues'] === []) {
            return null;
        }
        $values = $input['columnValues'];
        if (!is_array($values) || array_keys($values) === range(0, count($values) - 1)) {
            throw ConnectorError::nonRetryable('columnValues must be an object of column id to value.');
        }
        foreach (array_keys($values) as $column) {
            if (!self::isColumnId((string) $column)) {
                throw ConnectorError::nonRetryable('columnValues has a key that is not a column id.');
            }
        }

        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * An id monday.com answered, as a string: it may be a JSON string or a number.
     *
     * @param mixed $value
     */
    private static function scalarId($value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
