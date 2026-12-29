<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the Jira connector's operations against the connection's site: create an issue, update one, move one to a
 * status, comment on one and read one. Each operation's call is built once by request(), which both running it and
 * previewing it use (Integrations D-010). The issue an operation targets is the input's remoteId, which the link
 * supplies (D-014); a project is the input's, else the connection's default.
 *
 * - create_issue sets a `gaia` issue property holding the call's idempotency key, so an issue made by a retried or
 *   replayed create can be told from one made by hand.
 * - transition_issue reads the issue's available transitions and takes the one that leads to the status named; when
 *   none does, the result is the no_transition outcome. A preview cannot read them, so it shows the transition id as
 *   a placeholder.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraOperations
{
    public const NO_TRANSITION = 'no_transition';

    public const PROPERTY_KEY = 'gaia';
    public const TRANSITION_PLACEHOLDER = '(the transition to the status, found when the call is made)';

    private const ISSUE_ID_PATTERN = '/^(\d+|[A-Za-z][A-Za-z0-9_]*-\d+)\z/D';
    private const PROJECT_KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{1,99}\z/D';
    private const MAX_SUMMARY = 255;

    private const MAX_PRIORITY = 100;
    private const MAX_LABEL = 255;
    private const DEFAULT_ISSUE_TYPE = 'Task';

    private JiraApi $api;

    public function __construct(JiraApi $api)
    {
        $this->api = $api;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of JiraConnector's OP_ constants
     * @param array $input
     * @param ConnectorConnection $connection
     * @param string|null $idempotencyKey The call's idempotency key
     * @param string|null $transitionId For transition_issue, the transition found; a placeholder when null
     * @return JiraRequest
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection, ?string $idempotencyKey = null, ?string $transitionId = null): JiraRequest
    {
        switch ($operation) {
            case JiraConnector::OP_CREATE_ISSUE:
                return $this->createRequest($input, $connection, $idempotencyKey);
            case JiraConnector::OP_UPDATE_ISSUE:
                return $this->updateRequest($input);
            case JiraConnector::OP_TRANSITION_ISSUE:
                return $this->transitionRequest($input, $transitionId ?? self::TRANSITION_PLACEHOLDER);
            case JiraConnector::OP_ADD_COMMENT:
                return $this->commentRequest($input);
            case JiraConnector::OP_GET_ISSUE:
                return $this->getRequest($input);
            default:
                throw ConnectorError::nonRetryable('The Jira connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * POST /rest/api/3/issue.
     *
     * @param array $input summary, and optionally description, issueType, priority, labels, project
     * @param ConnectorConnection $connection
     * @param string|null $idempotencyKey
     * @return OperationResult {remoteId, remoteKey, remoteUrl}
     * @throws ConnectorError
     */
    public function createIssue(array $input, ConnectorConnection $connection, ?string $idempotencyKey): OperationResult
    {
        $request = $this->createRequest($input, $connection, $idempotencyKey);
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Creating the Jira issue');
        }
        $body = $response->body();
        $key = (string) ($body['key'] ?? '');
        if (($body['id'] ?? '') === '' || $key === '') {
            throw ConnectorError::nonRetryable('Jira created an issue but did not answer with its id and key.');
        }

        return OperationResult::success([
            'remoteId' => (string) $body['id'],
            'remoteKey' => $key,
            'remoteUrl' => self::browseUrl($connection, $key),
        ]);
    }

    /**
     * PUT /rest/api/3/issue/{id}.
     *
     * @param array $input remoteId, and at least one of summary, description, priority, labels
     * @param ConnectorConnection $connection
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function updateIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->updateRequest($input);
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Updating the Jira issue {$input['remoteId']}");
        }

        return OperationResult::success(['remoteId' => (string) $input['remoteId']]);
    }

    /**
     * Moves the issue to the status named, through the transition that leads there.
     *
     * @param array $input remoteId, status
     * @param ConnectorConnection $connection
     * @return OperationResult {remoteId, status}, or the no_transition outcome with {remoteId, status, available}
     * @throws ConnectorError
     */
    public function transitionIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->transitionRequest($input, self::TRANSITION_PLACEHOLDER);
        $id = (string) $input['remoteId'];
        $status = trim((string) $input['status']);

        $listing = $this->api->send('GET', '/rest/api/3/issue/' . rawurlencode($id) . '/transitions', $connection);
        if (!$listing->isSuccess()) {
            throw $this->api->failure($listing, "Reading the transitions of the Jira issue {$id}");
        }
        $available = [];
        $found = null;
        foreach ((array) ($listing->body()['transitions'] ?? []) as $transition) {
            if (!is_array($transition) || !isset($transition['id'])) {
                continue;
            }
            $target = (string) ($transition['to']['name'] ?? '');
            $available[] = $target;
            if ($found === null && $target !== '' && strcasecmp($target, $status) === 0) {
                $found = (string) $transition['id'];
            }
        }
        if ($found === null) {
            return OperationResult::outcome(self::NO_TRANSITION, ['remoteId' => $id, 'status' => $status, 'available' => array_values(array_unique($available))]);
        }

        $response = $this->api->sendRequest($this->transitionRequest($input, $found), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Moving the Jira issue {$id} to {$status}");
        }

        return OperationResult::success(['remoteId' => $id, 'status' => $status]);
    }

    /**
     * POST /rest/api/3/issue/{id}/comment.
     *
     * @param array $input remoteId, body (plain text)
     * @param ConnectorConnection $connection
     * @return OperationResult {id, remoteId}
     * @throws ConnectorError
     */
    public function addComment(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->commentRequest($input);
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Commenting on the Jira issue {$input['remoteId']}");
        }

        $commentId = $response->body()['id'] ?? null;
        if (!is_string($commentId) && !is_int($commentId)) {
            throw ConnectorError::nonRetryable("Jira answered without an id for the comment on {$input['remoteId']}.");
        }

        return OperationResult::success(['id' => (string) $commentId, 'remoteId' => (string) $input['remoteId']]);
    }

    /**
     * GET /rest/api/3/issue/{id}.
     *
     * @param array $input remoteId
     * @param ConnectorConnection $connection
     * @return OperationResult {id, key, summary, description, status, issueType, priority, labels, url}
     * @throws ConnectorError
     */
    public function getIssue(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->getRequest($input);
        $response = $this->api->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Reading the Jira issue {$input['remoteId']}");
        }
        $body = $response->body();
        $fields = (array) ($body['fields'] ?? []);
        $key = (string) ($body['key'] ?? '');

        return OperationResult::success([
            'id' => (string) ($body['id'] ?? ''),
            'key' => $key,
            'summary' => (string) ($fields['summary'] ?? ''),
            'description' => JiraAdf::toText($fields['description'] ?? null),
            'status' => (string) ($fields['status']['name'] ?? ''),
            'issueType' => (string) ($fields['issuetype']['name'] ?? ''),
            'priority' => (string) ($fields['priority']['name'] ?? ''),
            'labels' => array_values(array_filter((array) ($fields['labels'] ?? []), 'is_string')),
            'url' => $key === '' ? '' : self::browseUrl($connection, $key),
        ]);
    }

    /**
     * The project a call uses: the input's, else the connection's default.
     *
     * @param array $input
     * @param ConnectorConnection $connection
     * @return string
     * @throws ConnectorError Non-retryable when there is none or it is not a project key
     */
    public function projectKey(array $input, ConnectorConnection $connection): string
    {
        $project = $input['project'] ?? $connection->config(JiraConnector::FIELD_PROJECT_KEY);
        if (!is_string($project) || !preg_match(self::PROJECT_KEY_PATTERN, trim($project))) {
            throw ConnectorError::nonRetryable("No valid Jira project key: set it in the input or as the connection's default.");
        }

        return strtoupper(trim($project));
    }

    /**
     * @throws ConnectorError
     */
    private function createRequest(array $input, ConnectorConnection $connection, ?string $idempotencyKey): JiraRequest
    {
        $fields = [
            'project' => ['key' => $this->projectKey($input, $connection)],
            'summary' => $this->summary($input),
            'issuetype' => ['name' => $this->optionalString($input, 'issueType') ?? self::DEFAULT_ISSUE_TYPE],
        ];
        $description = $this->optionalString($input, 'description');
        if ($description !== null && trim($description) !== '') {
            $fields['description'] = JiraAdf::fromText($description);
        }
        $priority = $this->priority($input);
        if ($priority !== null) {
            $fields['priority'] = ['name' => $priority];
        }
        $labels = $this->labels($input);
        if ($labels !== null) {
            $fields['labels'] = $labels;
        }
        $payload = ['fields' => $fields];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $payload['properties'] = [['key' => self::PROPERTY_KEY, 'value' => ['idempotencyKey' => $idempotencyKey]]];
        }

        return new JiraRequest('POST', '/rest/api/3/issue', $payload);
    }

    /**
     * @throws ConnectorError
     */
    private function updateRequest(array $input): JiraRequest
    {
        $id = $this->issueId($input, 'update_issue');
        $fields = [];
        if (array_key_exists('summary', $input)) {
            $fields['summary'] = $this->summary($input);
        }
        if (array_key_exists('description', $input)) {
            $description = $this->optionalString($input, 'description');
            $fields['description'] = trim((string) $description) === '' ? null : JiraAdf::fromText($description);
        }
        $priority = $this->priority($input);
        if ($priority !== null) {
            $fields['priority'] = ['name' => $priority];
        }
        $labels = $this->labels($input);
        if ($labels !== null) {
            $fields['labels'] = $labels;
        }
        if ($fields === []) {
            throw ConnectorError::nonRetryable('update_issue needs at least one of summary, description, priority and labels.');
        }

        return new JiraRequest('PUT', '/rest/api/3/issue/' . rawurlencode($id), ['fields' => $fields]);
    }

    /**
     * @throws ConnectorError
     */
    private function transitionRequest(array $input, string $transitionId): JiraRequest
    {
        $id = $this->issueId($input, 'transition_issue');
        $status = $input['status'] ?? null;
        if (!is_string($status) || trim($status) === '') {
            throw ConnectorError::nonRetryable('transition_issue: status is required and must be a non-empty string.');
        }

        return new JiraRequest('POST', '/rest/api/3/issue/' . rawurlencode($id) . '/transitions', ['transition' => ['id' => $transitionId]]);
    }

    /**
     * @throws ConnectorError
     */
    private function commentRequest(array $input): JiraRequest
    {
        $id = $this->issueId($input, 'add_comment');
        $body = $input['body'] ?? null;
        if (!is_string($body) || trim($body) === '') {
            throw ConnectorError::nonRetryable('add_comment: body is required and must be a non-empty string.');
        }

        return new JiraRequest('POST', '/rest/api/3/issue/' . rawurlencode($id) . '/comment', ['body' => JiraAdf::fromText($body)]);
    }

    /**
     * @throws ConnectorError
     */
    private function getRequest(array $input): JiraRequest
    {
        $id = $this->issueId($input, 'get_issue');

        return new JiraRequest('GET', '/rest/api/3/issue/' . rawurlencode($id) . '?fields=summary,description,status,issuetype,priority,labels');
    }

    /**
     * @throws ConnectorError Non-retryable when the target issue is missing or is not an id or key
     */
    private function issueId(array $input, string $operation): string
    {
        $id = $input[OperationLink::REMOTE_ID] ?? null;
        if (is_int($id)) {
            $id = (string) $id;
        }
        if (!is_string($id) || !preg_match(self::ISSUE_ID_PATTERN, $id)) {
            throw ConnectorError::nonRetryable("{$operation}: remoteId must be a Jira issue id or key.");
        }

        return $id;
    }

    /**
     * @throws ConnectorError
     */
    private function summary(array $input): string
    {
        $summary = $input['summary'] ?? null;
        if (!is_string($summary) || trim($summary) === '' || strpbrk($summary, "\r\n") !== false || mb_strlen($summary) > self::MAX_SUMMARY) {
            throw ConnectorError::nonRetryable('summary must be one line of 1 to ' . self::MAX_SUMMARY . ' characters.');
        }

        return trim($summary);
    }

    /**
     * @throws ConnectorError
     */
    private function optionalString(array $input, string $field): ?string
    {
        if (!isset($input[$field])) {
            return null;
        }
        if (!is_string($input[$field])) {
            throw ConnectorError::nonRetryable("{$field} must be a string.");
        }

        return $input[$field];
    }

    /**
     * @return string|null Null when the input has no priority or a blank one (the project's default applies)
     * @throws ConnectorError When it is not a one-line string
     */
    private function priority(array $input): ?string
    {
        $priority = $this->optionalString($input, 'priority');
        if ($priority === null) {
            return null;
        }
        if (trim($priority) === '') {
            return null;
        }
        if (strpbrk($priority, "\r\n") !== false || mb_strlen($priority) > self::MAX_PRIORITY) {
            throw ConnectorError::nonRetryable('priority must be the name of a Jira priority.');
        }

        return trim($priority);
    }

    /**
     * @return string[]|null Null when the input has no labels
     * @throws ConnectorError When labels is not a list of strings without whitespace
     */
    private function labels(array $input): ?array
    {
        if (!array_key_exists('labels', $input)) {
            return null;
        }
        $labels = $input['labels'];
        if (!is_array($labels) || array_values($labels) !== $labels) {
            throw ConnectorError::nonRetryable('labels must be a list of strings.');
        }
        foreach ($labels as $label) {
            if (!is_string($label) || $label === '' || preg_match('/\s/', $label) || mb_strlen($label) > self::MAX_LABEL) {
                throw ConnectorError::nonRetryable('A Jira label is 1 to ' . self::MAX_LABEL . ' characters without whitespace.');
            }
        }

        return array_values(array_unique($labels));
    }

    private static function browseUrl(ConnectorConnection $connection, string $key): string
    {
        return JiraSite::from($connection->config(JiraConnector::FIELD_SITE_URL))->baseUrl() . '/browse/' . rawurlencode($key);
    }
}
