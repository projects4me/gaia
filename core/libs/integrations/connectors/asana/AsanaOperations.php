<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the Asana connector's operations: create a task, update one, move one to a section, comment on one and read
 * one. Each operation's call is built once by request(), which both running it and previewing it use (Integrations
 * D-010). The task an operation targets is the input's remoteId, which the link supplies (D-014). Asana wraps every
 * request body in `data`.
 *
 * - create_task puts the task in the input's project, else the connection's default project; without either it
 *   needs the connection's workspace.
 * - move_to_section takes a section by gid (`sectionGid`) or by name (`sectionName`). A name is looked up among the
 *   sections of the input's project, else the connection's default project; when none has it, the result is the
 *   no_section outcome, listing the sections there are. A preview cannot read the sections, so it shows the section
 *   as a placeholder.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsanaOperations
{
    public const NO_SECTION = 'no_section';

    public const SECTION_PLACEHOLDER = '(the section with the name, found when the call is made)';

    private const GID_PATTERN = '/^[0-9]{1,32}\z/D';
    private const MAX_NAME = 1024;
    private const MAX_NOTES = 65536;
    private const MAX_COMMENT = 65536;
    private const TASK_FIELDS = 'name,notes,completed,due_on,due_at,permalink_url,memberships.section.gid,memberships.project.gid';

    private AsanaApi $api;

    public function __construct(AsanaApi $api)
    {
        $this->api = $api;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of AsanaConnector's OP_ constants
     * @param string|null $sectionGid For move_to_section by name, the section found; a placeholder when null
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection, ?string $sectionGid = null): AsanaRequest
    {
        switch ($operation) {
            case AsanaConnector::OP_CREATE_TASK:
                return $this->createRequest($input, $connection);
            case AsanaConnector::OP_UPDATE_TASK:
                return $this->updateRequest($input);
            case AsanaConnector::OP_MOVE_TO_SECTION:
                return $this->moveRequest($input, $sectionGid ?? self::SECTION_PLACEHOLDER);
            case AsanaConnector::OP_ADD_COMMENT:
                return $this->commentRequest($input);
            case AsanaConnector::OP_GET_TASK:
                return $this->getRequest($input);
            default:
                throw ConnectorError::nonRetryable('The Asana connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * POST /tasks.
     *
     * @return OperationResult {remoteId, remoteUrl}
     * @throws ConnectorError
     */
    public function createTask(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->createRequest($input, $connection), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Creating the Asana task');
        }
        $data = $response->data();
        $gid = is_string($data['gid'] ?? null) ? $data['gid'] : '';
        if ($gid === '') {
            throw ConnectorError::nonRetryable('Asana created a task but did not answer with its gid.');
        }

        return OperationResult::success(['remoteId' => $gid, 'remoteUrl' => (string) ($data['permalink_url'] ?? '')]);
    }

    /**
     * PUT /tasks/{gid}.
     *
     * @return OperationResult {remoteId}
     * @throws ConnectorError
     */
    public function updateTask(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->updateRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Updating the Asana task {$input['remoteId']}");
        }

        return OperationResult::success(['remoteId' => (string) $input['remoteId']]);
    }

    /**
     * POST /sections/{gid}/addTask, to the section given by gid or found by name in the project.
     *
     * @return OperationResult {remoteId, sectionGid}, or the no_section outcome with {remoteId, sectionName, available}
     * @throws ConnectorError
     */
    public function moveToSection(array $input, ConnectorConnection $connection): OperationResult
    {
        $this->moveRequest($input, self::SECTION_PLACEHOLDER);
        $taskGid = (string) $input['remoteId'];
        $sectionGid = $this->gidInput($input, 'sectionGid');
        if ($sectionGid === null) {
            $name = trim((string) $input['sectionName']);
            $found = $this->findSection($this->projectGid($input, $connection), $name, $connection);
            if (is_array($found)) {
                return OperationResult::outcome(self::NO_SECTION, ['remoteId' => $taskGid, 'sectionName' => $name, 'available' => $found]);
            }
            $sectionGid = $found;
        }

        $response = $this->api->sendRequest($this->moveRequest($input, $sectionGid), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Moving the Asana task {$taskGid}");
        }

        return OperationResult::success(['remoteId' => $taskGid, 'sectionGid' => $sectionGid]);
    }

    /**
     * POST /tasks/{gid}/stories.
     *
     * @return OperationResult {id, remoteId}
     * @throws ConnectorError
     */
    public function addComment(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->commentRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Commenting on the Asana task {$input['remoteId']}");
        }
        $id = $response->data()['gid'] ?? null;
        if (!is_string($id) || $id === '') {
            throw ConnectorError::nonRetryable("Asana answered without a gid for the comment on {$input['remoteId']}.");
        }

        return OperationResult::success(['id' => $id, 'remoteId' => (string) $input['remoteId']]);
    }

    /**
     * GET /tasks/{gid}.
     *
     * @return OperationResult {id, name, notes, completed, due, url, sectionGids}
     * @throws ConnectorError
     */
    public function getTask(array $input, ConnectorConnection $connection): OperationResult
    {
        $response = $this->api->sendRequest($this->getRequest($input), $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Reading the Asana task {$input['remoteId']}");
        }
        $data = $response->data();
        $sections = [];
        foreach ((array) ($data['memberships'] ?? []) as $membership) {
            $gid = is_array($membership) && is_array($membership['section'] ?? null) ? ($membership['section']['gid'] ?? null) : null;
            if (is_string($gid) && $gid !== '') {
                $sections[] = $gid;
            }
        }
        $due = $data['due_at'] ?? $data['due_on'] ?? '';

        return OperationResult::success([
            'id' => (string) ($data['gid'] ?? ''),
            'name' => (string) ($data['name'] ?? ''),
            'notes' => (string) ($data['notes'] ?? ''),
            'completed' => ($data['completed'] ?? false) === true,
            'due' => is_string($due) ? $due : '',
            'url' => (string) ($data['permalink_url'] ?? ''),
            'sectionGids' => $sections,
        ]);
    }

    /**
     * Whether a value is an Asana gid (digits), for the connector's config checks.
     */
    public static function isGid($value): bool
    {
        return is_string($value) && preg_match(self::GID_PATTERN, $value) === 1;
    }

    /**
     * @return string|string[] The gid of the section named, or the names of the project's sections when none has it
     * @throws ConnectorError
     */
    private function findSection(string $projectGid, string $name, ConnectorConnection $connection)
    {
        $available = [];
        $found = null;
        $offset = null;
        $pages = 0;
        do {
            $query = ['opt_fields' => 'name', 'limit' => 100] + ($offset !== null ? ['offset' => $offset] : []);
            $listing = $this->api->send('GET', '/projects/' . $projectGid . '/sections', $connection, $query);
            if (!$listing->isSuccess()) {
                throw $this->api->failure($listing, "Reading the sections of the Asana project {$projectGid}");
            }
            foreach ($listing->data() as $section) {
                if (!is_array($section) || !is_string($section['name'] ?? null) || !is_string($section['gid'] ?? null)) {
                    continue;
                }
                $available[] = $section['name'];
                if ($found === null && mb_strtolower(trim($section['name'])) === mb_strtolower($name)) {
                    $found = $section['gid'];
                }
            }
            $next = $listing->body()['next_page'] ?? null;
            $offset = is_array($next) && is_string($next['offset'] ?? null) && $next['offset'] !== '' ? $next['offset'] : null;
        } while ($found === null && $offset !== null && ++$pages < 20);

        return $found ?? array_values(array_unique($available));
    }

    /**
     * @throws ConnectorError
     */
    private function createRequest(array $input, ConnectorConnection $connection): AsanaRequest
    {
        $data = ['name' => $this->name($input)];
        $project = $this->gidInput($input, 'projectGid') ?? $this->configGid($connection, AsanaConnector::FIELD_PROJECT_GID);
        if ($project !== null) {
            $data['projects'] = [$project];
        } else {
            $workspace = $this->configGid($connection, AsanaConnector::FIELD_WORKSPACE_GID);
            if ($workspace === null) {
                throw ConnectorError::nonRetryable("No Asana project or workspace: set projectGid in the input or a default project or workspace on the connection.");
            }
            $data['workspace'] = $workspace;
        }
        $this->putNotes($data, $input);
        if (isset($input['due']) && $input['due'] !== '') {
            $data += $this->due($input['due']);
        }

        return new AsanaRequest('POST', '/tasks', [], ['data' => $data]);
    }

    /**
     * @throws ConnectorError
     */
    private function updateRequest(array $input): AsanaRequest
    {
        $id = $this->taskGid($input, 'update_task');
        $data = [];
        if (array_key_exists('name', $input)) {
            $data['name'] = $this->name($input);
        }
        if (array_key_exists('description', $input)) {
            if ($input['description'] === null) {
                $input['description'] = '';
            }
            $this->putNotes($data, $input);
        }
        if (array_key_exists('due', $input)) {
            $data += $input['due'] === null || $input['due'] === '' ? ['due_on' => null, 'due_at' => null] : $this->due($input['due']);
        }
        if ($data === []) {
            throw ConnectorError::nonRetryable('update_task needs at least one of name, description and due.');
        }

        return new AsanaRequest('PUT', '/tasks/' . $id, [], ['data' => $data]);
    }

    /**
     * @throws ConnectorError
     */
    private function moveRequest(array $input, string $sectionGid): AsanaRequest
    {
        $id = $this->taskGid($input, 'move_to_section');
        $given = $this->gidInput($input, 'sectionGid');
        $name = $input['sectionName'] ?? null;
        $hasName = is_string($name) && trim($name) !== '';
        if ($given !== null && $hasName) {
            throw ConnectorError::nonRetryable('move_to_section takes a sectionGid or a sectionName, not both.');
        }
        if ($given === null && !$hasName) {
            throw ConnectorError::nonRetryable('move_to_section needs a sectionGid or a sectionName.');
        }

        return new AsanaRequest('POST', '/sections/' . rawurlencode($given ?? $sectionGid) . '/addTask', [], ['data' => ['task' => $id]]);
    }

    /**
     * @throws ConnectorError
     */
    private function commentRequest(array $input): AsanaRequest
    {
        $id = $this->taskGid($input, 'add_comment');
        $text = $input['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_COMMENT) {
            throw ConnectorError::nonRetryable('add_comment: text is required, 1 to ' . self::MAX_COMMENT . ' characters.');
        }

        return new AsanaRequest('POST', '/tasks/' . $id . '/stories', [], ['data' => ['text' => $text]]);
    }

    /**
     * @throws ConnectorError
     */
    private function getRequest(array $input): AsanaRequest
    {
        $id = $this->taskGid($input, 'get_task');

        return new AsanaRequest('GET', '/tasks/' . $id, ['opt_fields' => self::TASK_FIELDS]);
    }

    /**
     * @throws ConnectorError Non-retryable when the target task is missing or is not an Asana gid
     */
    private function taskGid(array $input, string $operation): string
    {
        $id = $input[OperationLink::REMOTE_ID] ?? null;
        if (!self::isGid($id)) {
            throw ConnectorError::nonRetryable("{$operation}: remoteId must be an Asana task gid.");
        }

        return $id;
    }

    /**
     * A gid the input names, or null when it names none.
     *
     * @throws ConnectorError When it is set and is not a gid
     */
    private function gidInput(array $input, string $field): ?string
    {
        if (!isset($input[$field]) || $input[$field] === '') {
            return null;
        }
        if (!self::isGid($input[$field])) {
            throw ConnectorError::nonRetryable("{$field} must be an Asana gid (digits).");
        }

        return $input[$field];
    }

    /**
     * A default gid of the connection's config: null when unset.
     */
    private function configGid(ConnectorConnection $connection, string $field): ?string
    {
        $value = $connection->config($field);
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!self::isGid($value)) {
            throw ConnectorError::nonRetryable("The connection's {$field} is not a valid Asana gid (digits).");
        }

        return $value;
    }

    /**
     * The project a section is looked up in.
     *
     * @throws ConnectorError
     */
    private function projectGid(array $input, ConnectorConnection $connection): string
    {
        $project = $this->gidInput($input, 'projectGid') ?? $this->configGid($connection, AsanaConnector::FIELD_PROJECT_GID);
        if ($project === null) {
            throw ConnectorError::nonRetryable('A section is found by name in a project: set projectGid in the input or a default project on the connection.');
        }

        return $project;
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
    private function putNotes(array &$data, array $input): void
    {
        if (!isset($input['description'])) {
            return;
        }
        if (!is_string($input['description']) || mb_strlen($input['description']) > self::MAX_NOTES) {
            throw ConnectorError::nonRetryable('description must be a string of at most ' . self::MAX_NOTES . ' characters.');
        }
        $data['notes'] = $input['description'];
    }

    /**
     * A date (YYYY-MM-DD) is Asana's due_on; a date-time is due_at, in UTC as Asana requires.
     *
     * @param mixed $due
     * @return array {due_on} or {due_at}
     * @throws ConnectorError
     */
    private function due($due): array
    {
        if (is_string($due) && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/D', $due, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ['due_on' => $due];
        }
        if (!is_string($due) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?\z/D', $due) || strtotime($due) === false) {
            throw ConnectorError::nonRetryable('due must be an ISO 8601 date or date-time.');
        }

        return ['due_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime($due))];
    }
}
