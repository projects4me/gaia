<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\AgentMemory;

use Gaia\Exception\Access;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Agentlesson;

/**
 * The rules of an agent's lessons (Agent memory contract 1.2): only the agent's own user proposes one (always as a
 * candidate), a lesson is one instruction of at most 300 characters with a kind and at least one subject reference as
 * evidence, and people may edit a lesson or retire it but not activate it or touch its weight. Each check returns a
 * message on the field at fault, or throws for a refusal that is not a bad value (403 for the wrong writer).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\AgentMemory
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentLessonRules
{
    const KINDS = ['preference', 'practice', 'mistake'];

    const STATUSES = ['candidate', 'active', 'retired'];

    const SUBJECT_TYPES = ['idea', 'issue'];

    const MAX_TEXT = 300;

    const AGENT_UNKNOWN = 'agentId must name an agent.';

    const WRITER_NOT_AGENT = 'Only the agent itself proposes a lesson.';

    const KIND_INVALID = 'kind must be preference, practice or mistake.';

    const TEXT_REQUIRED = 'text is required.';

    const TEXT_TOO_LONG = 'text is limited to 300 characters.';

    const EVIDENCE_INVALID = 'evidence must be a JSON list of at least one subject reference like {"type":"issue","id":"…"}.';

    const STATUS_INVALID = 'status must be candidate, active or retired.';

    const NEW_IS_CANDIDATE = 'A new lesson is a candidate with weight 0 and no mergedInto; consolidation changes that.';

    const KEY_FIXED = 'The agent of a lesson cannot be changed.';

    const PEOPLE_RETIRE_ONLY = 'People may edit a lesson or retire it; only the agent activates it or changes its weight.';

    const MERGE_NEEDS_RETIRED = 'mergedInto is only set on a retired lesson.';

    const MERGE_TARGET_INVALID = 'mergedInto must name another live lesson (not retired, not merged) of the same agent.';

    /**
     * A field of the row; null when the request left it out (reading an unset model property raises a notice).
     *
     * @param  Agentlesson $lesson
     * @param  string      $field
     * @return mixed
     */
    protected function value($lesson, $field)
    {
        return isset($lesson->$field) ? $lesson->$field : null;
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
     * Whether a live (not retired, not itself merged) lesson of the agent has the id.
     *
     * @param  string $id
     * @param  string $agentId
     * @return bool
     */
    protected function lessonExists($id, $agentId)
    {
        return Agentlesson::count([
            'conditions' => 'id = :id: AND agentId = :agentId: AND deleted = false AND status <> \'retired\''
                . " AND (mergedInto IS NULL OR mergedInto = '')",
            'bind' => ['id' => (string) $id, 'agentId' => (string) $agentId],
        ]) > 0;
    }

    /**
     * Check a new lesson and fill what the server owns: the agent's workspace, candidate status, weight 0.
     *
     * @param  Agentlesson $lesson
     * @param  string|null $writerId the user writing; null outside a request (the system), which is not checked
     * @return array|null  [field, message] of the first problem, null when the row may be saved
     * @throws Access
     */
    public function checkCreate($lesson, $writerId)
    {
        $agent = $this->findAgent($this->value($lesson, 'agentId'));
        if ($agent === null || empty($agent->workspaceId)) {
            return ['agentId', self::AGENT_UNKNOWN];
        }
        if ($writerId !== null && (string) $agent->userId !== (string) $writerId) {
            throw new Access(self::WRITER_NOT_AGENT);
        }

        $problem = $this->checkContent($lesson);
        if ($problem !== null) {
            return $problem;
        }
        $status = $this->value($lesson, 'status');
        $weight = $this->value($lesson, 'weight');
        $merged = $this->value($lesson, 'mergedInto');
        if ($status !== null && $status !== 'candidate') {
            return ['status', self::NEW_IS_CANDIDATE];
        }
        if ($weight !== null && (int) $weight !== 0) {
            return ['weight', self::NEW_IS_CANDIDATE];
        }
        if ($merged !== null && $merged !== '') {
            return ['mergedInto', self::NEW_IS_CANDIDATE];
        }

        $lesson->workspaceId = $agent->workspaceId;
        $lesson->status = 'candidate';
        $lesson->weight = 0;
        $lesson->mergedInto = null;

        return null;
    }

    /**
     * Check a change to a lesson. The agent's user (and the system) may move it through its statuses and merge it;
     * anyone else may edit its content and retire it.
     *
     * @param  Agentlesson $lesson
     * @param  array       $snapshot the stored values
     * @param  string|null $writerId
     * @return array|null  [field, message] of the first problem, null when the row may be saved
     */
    public function checkUpdate($lesson, array $snapshot, $writerId)
    {
        foreach (['agentId', 'workspaceId'] as $field) {
            if ((string) $this->value($lesson, $field) !== (string) $snapshot[$field]) {
                return [$field, self::KEY_FIXED];
            }
        }
        $problem = $this->checkContent($lesson);
        if ($problem !== null) {
            return $problem;
        }
        $status = (string) $this->value($lesson, 'status');
        if (!in_array($status, self::STATUSES, true)) {
            return ['status', self::STATUS_INVALID];
        }

        if (!$this->isAgentWriter($snapshot['agentId'], $writerId)) {
            if ((string) $snapshot['status'] !== $status && $status !== 'retired') {
                return ['status', self::PEOPLE_RETIRE_ONLY];
            }
            if ((int) $this->value($lesson, 'weight') !== (int) $snapshot['weight']) {
                return ['weight', self::PEOPLE_RETIRE_ONLY];
            }
            if ((string) $this->value($lesson, 'mergedInto') !== (string) $snapshot['mergedInto']) {
                return ['mergedInto', self::PEOPLE_RETIRE_ONLY];
            }
        }

        $merged = (string) $this->value($lesson, 'mergedInto');
        if ($merged !== '') {
            if ($status !== 'retired') {
                return ['mergedInto', self::MERGE_NEEDS_RETIRED];
            }
            if ($merged === (string) $this->value($lesson, 'id')
                || !$this->lessonExists($merged, (string) $snapshot['agentId'])) {
                return ['mergedInto', self::MERGE_TARGET_INVALID];
            }
        }

        return null;
    }

    /**
     * Whether the writer is the agent's own user, or the system.
     *
     * @param  string      $agentId
     * @param  string|null $writerId
     * @return bool
     */
    protected function isAgentWriter($agentId, $writerId)
    {
        if ($writerId === null) {
            return true;
        }
        $agent = $this->findAgent($agentId);

        return $agent !== null && (string) $agent->userId === (string) $writerId;
    }

    /**
     * The kind, text and evidence a lesson carries.
     *
     * @param  Agentlesson $lesson
     * @return array|null  [field, message] of the first problem
     */
    protected function checkContent($lesson)
    {
        if (!in_array($this->value($lesson, 'kind'), self::KINDS, true)) {
            return ['kind', self::KIND_INVALID];
        }
        $text = $this->value($lesson, 'text');
        if (!is_string($text) || trim($text) === '') {
            return ['text', self::TEXT_REQUIRED];
        }
        $lesson->text = $text = trim($text);
        if (mb_strlen($text) > self::MAX_TEXT) {
            return ['text', self::TEXT_TOO_LONG];
        }
        if (!$this->validEvidence($this->value($lesson, 'evidence'))) {
            return ['evidence', self::EVIDENCE_INVALID];
        }

        return null;
    }

    /**
     * Evidence is a JSON list of one or more {type: idea|issue, id: non-empty string}.
     *
     * @param  mixed $evidence
     * @return bool
     */
    protected function validEvidence($evidence)
    {
        if (!is_string($evidence)) {
            return false;
        }
        $list = json_decode($evidence, true);
        if (!is_array($list) || $list === [] || array_keys($list) !== range(0, count($list) - 1)) {
            return false;
        }
        foreach ($list as $reference) {
            if (!is_array($reference) || !isset($reference['type'], $reference['id'])
                || !in_array($reference['type'], self::SUBJECT_TYPES, true)
                || !is_string($reference['id']) || $reference['id'] === '') {
                return false;
            }
        }

        return true;
    }
}
