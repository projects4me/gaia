<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the Redmine connector's operations: create an issue, update one, set its status, add a note and read one. Each
 * operation's call is built once by request(), which both running it and previewing it use (Integrations D-010). The
 * issue an operation targets is the input's remoteId, which the link supplies (D-014). Redmine wraps every request
 * body in `issue`, and answers an update with 204 and no body.
 *
 * - create_issue goes in the input's project (id or identifier), else the connection's default project identifier.
 * - set_status takes a status by id (`statusId`) or by name (`status`). A name is looked up, case-insensitive, in
 *   /issue_statuses.json; when none has it, the result is the no_status outcome, listing the statuses there are. A
 *   preview cannot read the statuses, so it shows the status id as a placeholder.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RedmineOperations
{
    public const NO_STATUS = 'no_status';

    public const STATUS_PLACEHOLDER = '(the id of the status with the name, found when the call is made)';

    private const ID_PATTERN = '/^[1-9][0-9]{0,17}\z/D';
    private const PROJECT_PATTERN = '/^(?:[1-9][0-9]{0,17}|[a-z][a-z0-9_-]{0,99})\z/D';
    private const MAX_SUBJECT = 255;
    private const MAX_TEXT = 65536;

    private RedmineApi $api;

    public function __construct(RedmineApi $api)
    {
        $this->api = $api;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of RedmineConnector's OP_ constants
     * @param string|null $statusId For set_status by name, the status found; a placeholder when null
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection, ?string $statusId = null): RedmineRequest
    {
        switch ($operation) {
            case RedmineConnector::OP_CREATE_ISSUE:
                return $this->createRequest($input, $connection);
            case RedmineConnector::OP_UPDATE_ISSUE:
                return $this->updateRequest($input);
            case RedmineConnector::OP_SET_STATUS:
                return $this->statusRequest($input, $statusId ?? self::STATUS_PLACEHOLDER);
            case RedmineConnector::OP_ADD_NOTE:
                return $this->noteRequest($input);
            case RedmineConnector::OP_GET_ISSUE:
                return $this->getRequest($input);
            default:
                throw ConnectorError::nonRetryable('The Redmine connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * POST /issues.json.
     *
     * @return OperationResult {remoteId, remoteUrl}
     * @throws ConnectorError
     */
    public function createIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->createRequest($input, $connection), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Creating the Redmine issue');
        }
        $id = $response->member('issue')['id'] ?? null;
        $id = is_int($id) ? (string) $id : $id;
        if (!self::isId($id)) {
            throw ConnectorError::nonRetryable('Redmine created an issue but did not answer with its id.');
        }
        $site = RedmineSite::from($connection->config(RedmineConnector::FIELD_BASE_URL));

        return OperationResult::success(['remoteId' => $id, 'remoteUrl' => $site->baseUrl() . '/issues/' . $id]);
    }

    /**
     * PUT /issues/{id}.json.
     *
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function updateIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        return $this->put($this->updateRequest($input), $input, $connection, 'Updating');
    }

    /**
     * PUT /issues/{id}.json with the status, given by id or found by name.
     *
     * @return OperationResult {remoteId, statusId}, or the no_status outcome with {remoteId, status, available}
     * @throws ConnectorError
     */
    public function setStatus(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->statusRequest($input, self::STATUS_PLACEHOLDER);
        $statusId = $this->idInput($input, 'statusId');
        if ($statusId === null) {
            $name = trim((string) $input['status']);
            $found = $this->findStatus($name, $connection);
            if (is_array($found)) {
                return OperationResult::outcome(self::NO_STATUS, ['remoteId' => (string) $input['remoteId'], 'status' => $name, 'available' => $found]);
            }
            $statusId = $found;
        }
        $this->put($this->statusRequest($input, $statusId), $input, $connection, 'Setting the status of');

        return OperationResult::success(['remoteId' => (string) $input['remoteId'], 'statusId' => $statusId]);
    }

    /**
     * PUT /issues/{id}.json with `notes`: Redmine adds a journal entry.
     *
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function addNote(array $input, ConnectorConnection $connection): OperationResult
    {
        return $this->put($this->noteRequest($input), $input, $connection, 'Adding a note to');
    }

    /**
     * GET /issues/{id}.json.
     *
     * @return OperationResult {id, subject, description, status, statusId, project, assignee, dueDate, url}
     * @throws ConnectorError
     */
    public function getIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->getRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Reading the Redmine issue {$input['remoteId']}");
        }
        $issue = $response->member('issue');
        if (!is_array($issue) || !self::isId(is_int($issue['id'] ?? null) ? (string) $issue['id'] : ($issue['id'] ?? null))) {
            throw ConnectorError::nonRetryable("Redmine answered without the issue {$input['remoteId']}.");
        }
        $site = RedmineSite::from($connection->config(RedmineConnector::FIELD_BASE_URL));
        $id = (string) ($issue['id'] ?? '');

        return OperationResult::success([
            'id' => $id,
            'subject' => (string) ($issue['subject'] ?? ''),
            'description' => (string) ($issue['description'] ?? ''),
            'status' => (string) ($issue['status']['name'] ?? ''),
            'statusId' => (string) ($issue['status']['id'] ?? ''),
            'project' => (string) ($issue['project']['name'] ?? ''),
            'assignee' => (string) ($issue['assigned_to']['name'] ?? ''),
            'dueDate' => (string) ($issue['due_date'] ?? ''),
            'url' => $site->baseUrl() . '/issues/' . $id,
        ]);
    }

    /**
     * Whether a value is a Redmine numeric id, for the connector's checks.
     */
    public static function isId($value): bool
    {
        return is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * Whether a value is a Redmine project reference: a numeric id or an identifier (lower case letters, digits,
     * dashes and underscores).
     */
    public static function isProject($value): bool
    {
        return is_string($value) && preg_match(self::PROJECT_PATTERN, $value) === 1;
    }

    /**
     * @throws ConnectorError
     */
    private function put(RedmineRequest $request, array $input, ConnectorConnection $connection, string $what): OperationResult
    {
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "{$what} the Redmine issue {$input['remoteId']}");
        }

        return OperationResult::success(['remoteId' => (string) $input['remoteId']]);
    }

    /**
     * @return string|string[] The id of the status named, or the names of the statuses when none has it
     * @throws ConnectorError
     */
    private function findStatus(string $name, ConnectorConnection $connection)
    {
        $listing = $this->api->send('GET', '/issue_statuses.json', $connection);
        if (!$listing->isSuccess()) {
            throw $this->api->failure($listing, 'Reading the Redmine issue statuses');
        }
        $statuses = $listing->member('issue_statuses');
        if (!is_array($statuses) || $statuses === []) {
            throw ConnectorError::nonRetryable('Redmine answered without a list of issue statuses.');
        }
        $available = [];
        $found = null;
        foreach ($statuses as $status) {
            $id = is_array($status) ? ($status['id'] ?? null) : null;
            $id = is_int($id) ? (string) $id : $id;
            if (!is_array($status) || !is_string($status['name'] ?? null) || !self::isId($id)) {
                continue;
            }
            $available[] = $status['name'];
            if ($found === null && mb_strtolower(trim($status['name'])) === mb_strtolower($name)) {
                $found = $id;
            }
        }

        return $found ?? $available;
    }

    /**
     * A project reference trimmed, or null when it is absent or blank.
     *
     * @param mixed $value
     * @return mixed
     */
    private function projectInput($value)
    {
        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        return $value;
    }

    /**
     * @throws ConnectorError
     */
    private function createRequest(array $input, ConnectorConnection $connection): RedmineRequest
    {
        $project = $this->projectInput($input['project'] ?? null) ?? $this->projectInput($connection->config(RedmineConnector::FIELD_PROJECT));
        if ($project === null) {
            throw ConnectorError::nonRetryable('No Redmine project: set project in the input or a default project on the connection.');
        }
        if (!self::isProject($project)) {
            throw ConnectorError::nonRetryable('project must be a Redmine project id or identifier.');
        }
        $issue = ['project_id' => $project, 'subject' => $this->subject($input)];
        $this->putCommon($issue, $input);
        foreach (['trackerId' => 'tracker_id', 'priorityId' => 'priority_id'] as $field => $key) {
            $value = $this->idInput($input, $field);
            if ($value !== null) {
                $issue[$key] = (int) $value;
            }
        }

        return new RedmineRequest('POST', '/issues.json', [], ['issue' => $issue]);
    }

    /**
     * @throws ConnectorError
     */
    private function updateRequest(array $input): RedmineRequest
    {
        $id = $this->issueId($input, 'update_issue');
        $issue = [];
        if (array_key_exists('subject', $input)) {
            $issue['subject'] = $this->subject($input);
        }
        $this->putCommon($issue, $input);
        $priority = $this->idInput($input, 'priorityId');
        if ($priority !== null) {
            $issue['priority_id'] = (int) $priority;
        }
        if ($issue === []) {
            throw ConnectorError::nonRetryable('update_issue needs at least one of subject, description, assigneeId, dueDate and priorityId.');
        }

        return new RedmineRequest('PUT', '/issues/' . $id . '.json', [], ['issue' => $issue]);
    }

    /**
     * @throws ConnectorError
     */
    private function statusRequest(array $input, string $statusId): RedmineRequest
    {
        $id = $this->issueId($input, 'set_status');
        $given = $this->idInput($input, 'statusId');
        $name = $input['status'] ?? null;
        $hasName = is_string($name) && trim($name) !== '';
        if ($given !== null && $hasName) {
            throw ConnectorError::nonRetryable('set_status takes a statusId or a status name, not both.');
        }
        if ($given === null && !$hasName) {
            throw ConnectorError::nonRetryable('set_status needs a statusId or a status name.');
        }
        $value = $given ?? $statusId;

        return new RedmineRequest('PUT', '/issues/' . $id . '.json', [], ['issue' => ['status_id' => self::isId($value) ? (int) $value : $value]]);
    }

    /**
     * @throws ConnectorError
     */
    private function noteRequest(array $input): RedmineRequest
    {
        $id = $this->issueId($input, 'add_note');
        $text = $input['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_TEXT) {
            throw ConnectorError::nonRetryable('add_note: text is required, 1 to ' . self::MAX_TEXT . ' characters.');
        }
        $issue = ['notes' => $text];
        if (isset($input['private'])) {
            if (!is_bool($input['private'])) {
                throw ConnectorError::nonRetryable('add_note: private must be true or false.');
            }
            $issue['private_notes'] = $input['private'];
        }

        return new RedmineRequest('PUT', '/issues/' . $id . '.json', [], ['issue' => $issue]);
    }

    /**
     * @throws ConnectorError
     */
    private function getRequest(array $input): RedmineRequest
    {
        return new RedmineRequest('GET', '/issues/' . $this->issueId($input, 'get_issue') . '.json');
    }

    /**
     * The fields create and update share: description, assignee and due date.
     *
     * @throws ConnectorError
     */
    private function putCommon(array &$issue, array $input): void
    {
        if (array_key_exists('description', $input)) {
            $description = $input['description'] ?? '';
            if (!is_string($description) || mb_strlen($description) > self::MAX_TEXT) {
                throw ConnectorError::nonRetryable('description must be a string of at most ' . self::MAX_TEXT . ' characters.');
            }
            $issue['description'] = $description;
        }
        if (array_key_exists('assigneeId', $input)) {
            $assignee = $input['assigneeId'] === null || $input['assigneeId'] === '' ? '' : $this->idInput($input, 'assigneeId');
            $issue['assigned_to_id'] = $assignee === '' ? null : (int) $assignee;
        }
        if (array_key_exists('dueDate', $input)) {
            $due = $input['dueDate'];
            if ($due === null || $due === '') {
                $issue['due_date'] = null;
            } elseif (is_string($due) && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/D', $due, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $issue['due_date'] = $due;
            } else {
                throw ConnectorError::nonRetryable('dueDate must be a date (YYYY-MM-DD).');
            }
        }
    }

    /**
     * @throws ConnectorError Non-retryable when the target issue is missing or is not a Redmine id
     */
    private function issueId(array $input, string $operation): string
    {
        $id = $input[OperationLink::REMOTE_ID] ?? null;
        if (!self::isId($id)) {
            throw ConnectorError::nonRetryable("{$operation}: remoteId must be a Redmine issue id (digits).");
        }

        return $id;
    }

    /**
     * An id the input names (a number or digits), or null when it names none.
     *
     * @throws ConnectorError When it is set and is not an id
     */
    private function idInput(array $input, string $field): ?string
    {
        if (!isset($input[$field]) || $input[$field] === '') {
            return null;
        }
        $value = is_int($input[$field]) ? (string) $input[$field] : $input[$field];
        if (!self::isId($value)) {
            throw ConnectorError::nonRetryable("{$field} must be a Redmine id (digits).");
        }

        return $value;
    }

    /**
     * @throws ConnectorError
     */
    private function subject(array $input): string
    {
        $subject = $input['subject'] ?? null;
        if (!is_string($subject) || trim($subject) === '' || mb_strlen($subject) > self::MAX_SUBJECT) {
            throw ConnectorError::nonRetryable('subject must be 1 to ' . self::MAX_SUBJECT . ' characters.');
        }

        return $subject;
    }
}
