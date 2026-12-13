<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\AgentMemory;

use Gaia\Exception\Access;
use Gaia\Exception\Conflict;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentstate;

/**
 * The rules of an agent's working state (Agent memory contract 1.1): one live row per agent and subject, written only
 * by the agent's own user, a body of at most 8,000 characters of JSON, and a version that rises on every write and must
 * be the stored one. Each check returns a message on the field at fault, or throws for a refusal that is not a bad
 * value (403 for another writer, 409 for a taken subject or a stale version).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\AgentMemory
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStateRules
{
    const SUBJECT_TYPES = ['idea', 'issue'];

    const MAX_BODY = 8000;

    const AGENT_UNKNOWN = 'agentId must name an agent.';

    const WRITER_NOT_AGENT = 'Only the agent itself writes its working state.';

    const SUBJECT_TYPE_INVALID = 'subjectType must be idea or issue.';

    const SUBJECT_REQUIRED = 'subjectId is required.';

    const BODY_INVALID = 'body must be a JSON object.';

    const BODY_TOO_LONG = 'body is limited to 8000 characters.';

    const KEY_FIXED = 'The agent, subject type and subject of a working state cannot be changed.';

    const SUBJECT_TAKEN = 'This agent already has a working state for this subject; update it instead.';

    const STALE_VERSION = 'The working state changed since you read it: reread it and write again with its current version.';

    /**
     * A field of the row; null when the request left it out (reading an unset model property raises a notice).
     *
     * @param  Agentstate $state
     * @param  string     $field
     * @return mixed
     */
    protected function value($state, $field)
    {
        return isset($state->$field) ? $state->$field : null;
    }

    /**
     * The agent behind an id, null when there is none (or it is deleted).
     *
     * @param  string|null $agentId
     * @return Agent|null
     */
    protected function findAgent($agentId)
    {
        if ($agentId === null || $agentId === '') {
            return null;
        }

        $agent = Agent::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => (string) $agentId],
        ]);

        return $agent ?: null;
    }

    /**
     * Whether another live row holds the same agent and subject.
     *
     * @param  Agentstate $state
     * @return bool
     */
    protected function subjectTaken($state)
    {
        return Agentstate::count([
            'conditions' => 'agentId = :agentId: AND subjectType = :type: AND subjectId = :subjectId: AND deleted = false'
                . ' AND id <> :id:',
            'bind' => [
                'agentId' => (string) $this->value($state, 'agentId'),
                'type' => (string) $this->value($state, 'subjectType'),
                'subjectId' => (string) $this->value($state, 'subjectId'),
                'id' => (string) $this->value($state, 'id'),
            ],
        ]) > 0;
    }

    /**
     * Check a new row and fill what the server owns: the agent's workspace and version 1.
     *
     * @param  Agentstate  $state
     * @param  string|null $writerId the user writing; null outside a request (the system), which is not checked
     * @return array|null  [field, message] of the first problem, null when the row may be saved
     * @throws Access
     * @throws Conflict
     */
    public function checkCreate($state, $writerId)
    {
        $agent = $this->findAgent($this->value($state, 'agentId'));
        if ($agent === null) {
            return ['agentId', self::AGENT_UNKNOWN];
        }
        $this->assertWriter($agent, $writerId);

        if (!in_array($this->value($state, 'subjectType'), self::SUBJECT_TYPES, true)) {
            return ['subjectType', self::SUBJECT_TYPE_INVALID];
        }
        if ((string) $this->value($state, 'subjectId') === '') {
            return ['subjectId', self::SUBJECT_REQUIRED];
        }
        $problem = $this->checkBody($this->value($state, 'body'));
        if ($problem !== null) {
            return ['body', $problem];
        }
        if ($this->subjectTaken($state)) {
            throw new Conflict(self::SUBJECT_TAKEN);
        }

        $state->workspaceId = $agent->workspaceId;
        $state->version = 1;

        return null;
    }

    /**
     * Check a change to a row: same writer rule, same key, the stored version named; then raise the version.
     *
     * @param  Agentstate  $state
     * @param  array       $snapshot the stored values
     * @param  string|null $writerId
     * @return array|null  [field, message] of the first problem, null when the row may be saved
     * @throws Access
     * @throws Conflict
     */
    public function checkUpdate($state, array $snapshot, $writerId)
    {
        $agent = $this->findAgent($snapshot['agentId']);
        if ($agent !== null) {
            $this->assertWriter($agent, $writerId);
        } elseif ($writerId !== null) {
            throw new Access(self::WRITER_NOT_AGENT);
        }

        foreach (['agentId', 'subjectType', 'subjectId', 'workspaceId'] as $field) {
            if ((string) $this->value($state, $field) !== (string) $snapshot[$field]) {
                return [$field, self::KEY_FIXED];
            }
        }
        $problem = $this->checkBody($this->value($state, 'body'));
        if ($problem !== null) {
            return ['body', $problem];
        }
        if ((int) $this->value($state, 'version') !== (int) $snapshot['version']) {
            throw new Conflict(self::STALE_VERSION);
        }

        $state->version = (int) $snapshot['version'] + 1;

        return null;
    }

    /**
     * Only the agent's own user may write: a person (or another agent) is refused, even with the module permission.
     *
     * @param  Agent       $agent
     * @param  string|null $writerId
     * @return void
     * @throws Access
     */
    protected function assertWriter($agent, $writerId)
    {
        if ($writerId !== null && (string) $agent->userId !== (string) $writerId) {
            throw new Access(self::WRITER_NOT_AGENT);
        }
    }

    /**
     * The body is a JSON object of at most MAX_BODY characters; an empty body is allowed.
     *
     * @param  mixed $body
     * @return string|null the problem, null when fine
     */
    protected function checkBody($body)
    {
        if ($body === null || $body === '') {
            return null;
        }
        if (!is_string($body) || mb_strlen($body) > self::MAX_BODY) {
            return is_string($body) ? self::BODY_TOO_LONG : self::BODY_INVALID;
        }
        // Without the assoc flag a JSON object is a stdClass and a list or scalar is not, so "[]" and "[1]" are refused
        // while {"0":1} is kept.
        $decoded = json_decode($body);
        if (!($decoded instanceof \stdClass)) {
            return self::BODY_INVALID;
        }

        return null;
    }
}
