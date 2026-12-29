<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Trello;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the Trello connector's operations: create a card, update one, move one to a list, comment on one and read one.
 * Each operation's call is built once by request(), which both running it and previewing it use (Integrations D-010).
 * The card an operation targets is the input's remoteId, which the link supplies (D-014); a list is the input's
 * listId, else the connection's default list.
 *
 * - move_card takes a list by id (`listId`) or by name (`listName`). A name is looked up among the open lists of the
 *   card's board; when none has it, the result is the no_list outcome, listing the lists there are. A preview cannot
 *   read the lists, so it shows the list id as a placeholder.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Trello
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TrelloOperations
{
    public const NO_LIST = 'no_list';

    public const LIST_PLACEHOLDER = '(the list with the name, found when the call is made)';

    private const CARD_ID_PATTERN = '/^([a-f0-9]{24}|[A-Za-z0-9]{8})\z/D';
    private const OBJECT_ID_PATTERN = '/^[a-f0-9]{24}\z/D';
    private const MAX_NAME = 16384;
    private const MAX_DESCRIPTION = 16384;
    private const MAX_COMMENT = 16384;
    private const CARD_FIELDS = 'name,desc,idList,due,closed,shortUrl,labels';

    private TrelloApi $api;

    public function __construct(TrelloApi $api)
    {
        $this->api = $api;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of TrelloConnector's OP_ constants
     * @param array $input
     * @param ConnectorConnection $connection
     * @param string|null $listId For move_card by name, the list found; a placeholder when null
     * @return TrelloRequest
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection, ?string $listId = null): TrelloRequest
    {
        switch ($operation) {
            case TrelloConnector::OP_CREATE_CARD:
                return $this->createRequest($input, $connection);
            case TrelloConnector::OP_UPDATE_CARD:
                return $this->updateRequest($input);
            case TrelloConnector::OP_MOVE_CARD:
                return $this->moveRequest($input, $listId ?? self::LIST_PLACEHOLDER);
            case TrelloConnector::OP_ADD_COMMENT:
                return $this->commentRequest($input);
            case TrelloConnector::OP_GET_CARD:
                return $this->getRequest($input);
            default:
                throw ConnectorError::nonRetryable('The Trello connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * POST /cards.
     *
     * @return OperationResult {remoteId, remoteUrl}
     * @throws ConnectorError
     */
    public function createCard(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->createRequest($input, $connection), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Creating the Trello card');
        }
        $body = $response->body();
        $id = (string) ($body['id'] ?? '');
        if ($id === '') {
            throw ConnectorError::nonRetryable('Trello created a card but did not answer with its id.');
        }

        return OperationResult::success(['remoteId' => $id, 'remoteUrl' => (string) ($body['shortUrl'] ?? $body['url'] ?? '')]);
    }

    /**
     * PUT /cards/{id}.
     *
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function updateCard(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->updateRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Updating the Trello card {$input['remoteId']}");
        }

        return OperationResult::success(['remoteId' => (string) $input['remoteId']]);
    }

    /**
     * Moves the card to the list given by id, or found by name on the card's board.
     *
     * @return OperationResult {remoteId, listId}, or the no_list outcome with {remoteId, listName, available}
     * @throws ConnectorError
     */
    public function moveCard(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->moveRequest($input, self::LIST_PLACEHOLDER);
        $cardId = (string) $input['remoteId'];
        $listId = $this->idInput($input, 'listId');
        if ($listId === null) {
            $name = trim((string) $input['listName']);
            $found = $this->findList($cardId, $name, $connection);
            if (is_array($found)) {
                return OperationResult::outcome(self::NO_LIST, ['remoteId' => $cardId, 'listName' => $name, 'available' => $found]);
            }
            $listId = $found;
        }

        $response = $this->api->sendRequest($this->moveRequest($input, $listId), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Moving the Trello card {$cardId}");
        }

        return OperationResult::success(['remoteId' => $cardId, 'listId' => $listId]);
    }

    /**
     * POST /cards/{id}/actions/comments.
     *
     * @return OperationResult {id, remoteId}
     * @throws ConnectorError
     */
    public function addComment(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->commentRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Commenting on the Trello card {$input['remoteId']}");
        }
        $commentId = $response->body()['id'] ?? null;
        if (!is_string($commentId) || $commentId === '') {
            throw ConnectorError::nonRetryable("Trello answered without an id for the comment on {$input['remoteId']}.");
        }

        return OperationResult::success(['id' => $commentId, 'remoteId' => (string) $input['remoteId']]);
    }

    /**
     * GET /cards/{id}.
     *
     * @return OperationResult {id, name, description, listId, due, closed, url, labels}
     * @throws ConnectorError
     */
    public function getCard(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->getRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Reading the Trello card {$input['remoteId']}");
        }
        $body = $response->body();
        $labels = [];
        foreach ((array) ($body['labels'] ?? []) as $label) {
            if (is_array($label) && is_string($label['name'] ?? null) && $label['name'] !== '') {
                $labels[] = $label['name'];
            }
        }

        return OperationResult::success([
            'id' => (string) ($body['id'] ?? ''),
            'name' => (string) ($body['name'] ?? ''),
            'description' => (string) ($body['desc'] ?? ''),
            'listId' => (string) ($body['idList'] ?? ''),
            'due' => is_string($body['due'] ?? null) ? $body['due'] : '',
            'closed' => ($body['closed'] ?? false) === true,
            'url' => (string) ($body['shortUrl'] ?? ''),
            'labels' => $labels,
        ]);
    }

    /**
     * Whether a value is a Trello object id (24 hex characters), for the connector's config checks.
     */
    public static function isObjectId($value): bool
    {
        return is_string($value) && preg_match(self::OBJECT_ID_PATTERN, $value) === 1;
    }

    /**
     * The open lists of a board, in Trello's order; closed lists and entries without an id and name are left out.
     *
     * @return array<int, array{id: string, name: string}>
     * @throws ConnectorError
     */
    public function openLists(string $boardId, ConnectorConnection $connection): array
    {
        if (!self::isObjectId($boardId)) {
            throw ConnectorError::nonRetryable('A Trello board id is 24 hexadecimal characters.');
        }
        $listing = $this->api->send('GET', '/boards/' . $boardId . '/lists', $connection, ['filter' => 'open', 'fields' => 'name,closed']);
        if (!$listing->isSuccess()) {
            throw $this->api->failure($listing, "Reading the lists of the Trello board {$boardId}");
        }
        $body = $listing->body();
        if (!is_array($body)) {
            throw ConnectorError::nonRetryable("Trello answered the lists of the board {$boardId} in an unexpected form.");
        }
        $lists = [];
        foreach ($body as $list) {
            if (!is_array($list) || !is_string($list['name'] ?? null) || !is_string($list['id'] ?? null) || ($list['closed'] ?? false) === true) {
                continue;
            }
            $lists[] = ['id' => $list['id'], 'name' => $list['name']];
        }

        return $lists;
    }

    /**
     * @return string|string[] The id of the list named, or the names of the open lists when none has it
     * @throws ConnectorError
     */
    private function findList(string $cardId, string $name, ConnectorConnection $connection)
    {
        $board = $this->api->send('GET', '/cards/' . rawurlencode($cardId) . '/board', $connection, ['fields' => 'id']);
        if (!$board->isSuccess()) {
            throw $this->api->failure($board, "Reading the board of the Trello card {$cardId}");
        }
        $boardId = (string) ($board->body()['id'] ?? '');
        if (!self::isObjectId($boardId)) {
            throw ConnectorError::nonRetryable("Trello answered without the board of the card {$cardId}.");
        }
        $available = [];
        $found = null;
        foreach ($this->openLists($boardId, $connection) as $list) {
            $available[] = $list['name'];
            if ($found === null && mb_strtolower(trim($list['name'])) === mb_strtolower($name)) {
                $found = $list['id'];
            }
        }

        return $found ?? array_values(array_unique($available));
    }

    /**
     * @throws ConnectorError
     */
    private function createRequest(array $input, ConnectorConnection $connection): TrelloRequest
    {
        $body = [
            'idList' => $this->defaultListId($input, $connection),
            'name' => $this->name($input),
        ];
        $this->putOptional($body, $input, 'description', 'desc', self::MAX_DESCRIPTION);
        $due = $this->due($input);
        if ($due !== null) {
            $body['due'] = $due;
        }

        return new TrelloRequest('POST', '/cards', [], $body);
    }

    /**
     * @throws ConnectorError
     */
    private function updateRequest(array $input): TrelloRequest
    {
        $id = $this->cardId($input, 'update_card');
        $body = [];
        if (array_key_exists('name', $input)) {
            $body['name'] = $this->name($input);
        }
        if (array_key_exists('description', $input)) {
            if ($input['description'] === null) {
                $input['description'] = '';
            }
            $this->putOptional($body, $input, 'description', 'desc', self::MAX_DESCRIPTION);
        }
        if (array_key_exists('due', $input)) {
            $body['due'] = $this->due($input);
        }
        if ($body === []) {
            throw ConnectorError::nonRetryable('update_card needs at least one of name, description and due.');
        }

        return new TrelloRequest('PUT', '/cards/' . rawurlencode($id), [], $body);
    }

    /**
     * @throws ConnectorError
     */
    private function moveRequest(array $input, string $listId): TrelloRequest
    {
        $id = $this->cardId($input, 'move_card');
        $given = $this->idInput($input, 'listId');
        $name = $input['listName'] ?? null;
        $hasName = is_string($name) && trim($name) !== '';
        if ($given !== null && $hasName) {
            throw ConnectorError::nonRetryable('move_card takes a listId or a listName, not both.');
        }
        if ($given === null && !$hasName) {
            throw ConnectorError::nonRetryable('move_card needs a listId or a listName.');
        }

        return new TrelloRequest('PUT', '/cards/' . rawurlencode($id), [], ['idList' => $given ?? $listId]);
    }

    /**
     * @throws ConnectorError
     */
    private function commentRequest(array $input): TrelloRequest
    {
        $id = $this->cardId($input, 'add_comment');
        $text = $input['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_COMMENT) {
            throw ConnectorError::nonRetryable('add_comment: text is required, 1 to ' . self::MAX_COMMENT . ' characters.');
        }

        return new TrelloRequest('POST', '/cards/' . rawurlencode($id) . '/actions/comments', [], ['text' => $text]);
    }

    /**
     * @throws ConnectorError
     */
    private function getRequest(array $input): TrelloRequest
    {
        $id = $this->cardId($input, 'get_card');

        return new TrelloRequest('GET', '/cards/' . rawurlencode($id), ['fields' => self::CARD_FIELDS]);
    }

    /**
     * @throws ConnectorError Non-retryable when the target card is missing or is not a Trello card id
     */
    private function cardId(array $input, string $operation): string
    {
        $id = $input[OperationLink::REMOTE_ID] ?? null;
        if (!is_string($id) || !preg_match(self::CARD_ID_PATTERN, $id)) {
            throw ConnectorError::nonRetryable("{$operation}: remoteId must be a Trello card id.");
        }

        return $id;
    }

    /**
     * An id the input names, or null when it names none.
     *
     * @throws ConnectorError When it is set and is not an object id
     */
    private function idInput(array $input, string $field): ?string
    {
        if (!isset($input[$field]) || $input[$field] === '') {
            return null;
        }
        if (!self::isObjectId($input[$field])) {
            throw ConnectorError::nonRetryable("{$field} must be a Trello id (24 hexadecimal characters).");
        }

        return $input[$field];
    }

    /**
     * The input's list, else the connection's default.
     *
     * @throws ConnectorError
     */
    private function defaultListId(array $input, ConnectorConnection $connection): string
    {
        $list = $this->idInput($input, 'listId') ?? $connection->config(TrelloConnector::FIELD_LIST_ID);
        if (!self::isObjectId($list)) {
            throw ConnectorError::nonRetryable("No valid Trello list id: set listId in the input or as the connection's default.");
        }

        return $list;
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
     * @throws ConnectorError
     */
    private function putOptional(array &$body, array $input, string $field, string $as, int $max): void
    {
        if (!isset($input[$field])) {
            return;
        }
        if (!is_string($input[$field]) || mb_strlen($input[$field]) > $max) {
            throw ConnectorError::nonRetryable("{$field} must be a string of at most {$max} characters.");
        }
        $body[$as] = $input[$field];
    }

    /**
     * The due date: null when the input has none (or clears it, in update_card), else an ISO 8601 date-time.
     *
     * @throws ConnectorError
     */
    private function due(array $input): ?string
    {
        if (!isset($input['due']) || $input['due'] === '') {
            return null;
        }
        if (!is_string($input['due']) || !preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $input['due']) || strtotime($input['due']) === false) {
            throw ConnectorError::nonRetryable('due must be an ISO 8601 date-time.');
        }

        return $input['due'];
    }
}
