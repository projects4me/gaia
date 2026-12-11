<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Docs\DocassistLimits;
use Gaia\Libraries\Docs\DocassistRunPolicy;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\Doc;
use Gaia\MVC\Models\Projectai;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards the log of AI requests on a doc (Docs AI, Docassist D-008).
 *
 * Create: the doc exists and is not locked (D-005), the kind and prompt are valid, and the project's Projectai exists
 * and is enabled (ai_disabled). The project, the acting agent and the doc's AI mode (aiMode) are never taken from the
 * payload: they come from the doc and the Projectai. DocassistRunPolicy decides whether the caller may start a run of
 * the kind in the doc's mode and whom it is for: a person's ask or review is for the current user; a proactive run is
 * logged by the acting agent for the person whose edit triggered it. Ask and review start queued (handed to Ares);
 * a proactive run starts running (Clio already runs it). A refusal saves no row, except a request over one of the
 * project's limits (DocassistLimits): it is saved as rejected with the limit's reason code. Proactive runs count
 * toward the budgets only, not the rates.
 *
 * Update: only the user named in agentUserId may update; only status, reason, usage and dateFinished change; the
 * status only moves forward; a closed or rejected row never changes.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docassistBehavior extends Behavior implements BehaviorInterface
{
    const KINDS = ['ask', 'review', DocassistRunPolicy::PROACTIVE];
    const PROMPT_MAX = 4000;
    const BLOCK_IDS_MAX = 50;
    const BLOCK_ID_PATTERN = '/^[0-9a-z]{12}$/';
    const REASON_MAX = 50;
    const INT_MAX = 2147483647;
    const COST_MAX = 1000000000;
    const OPEN = ['queued', 'sent', 'running'];
    const CLOSED = ['rejected', 'done', 'failed', 'stopped'];
    const USAGE = ['inputTokens', 'outputTokens'];

    /**
     * What each status may move to; every open status moves forward only.
     */
    const TRANSITIONS = [
        'queued' => ['sent', 'running', 'done', 'failed', 'stopped'],
        'sent' => ['running', 'done', 'failed', 'stopped'],
        'running' => ['done', 'failed', 'stopped'],
    ];

    /**
     * The fields only the create sets; an update that changes any of them is refused.
     */
    const FIXED = ['docId', 'projectId', 'kind', 'aiMode', 'prompt', 'blockIds', 'requestedBy', 'agentId', 'agentUserId', 'createdUser', 'createdUserName', 'dateCreated', 'deleted'];

    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if (method_exists($this, $eventType)) {
            return $this->$eventType($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnCreate($model)
    {
        $kind = $model->kind ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return $this->reject($model, 'kind', 'kind must be ask, review or proactive.');
        }
        if (!$this->checkPrompt($model) || !$this->checkBlockIds($model)) {
            return false;
        }
        $doc = $this->findDoc($model);
        if (!$doc) {
            return $this->reject($model, 'docId', 'docId must be an existing doc.');
        }
        if (docBehavior::isLocked($doc->locked ?? null)) {
            return $this->reject($model, 'docId', 'The doc is locked; AI cannot be asked about it.');
        }
        // The ACL scope was checked against the payload's projectId; a different project would be a cross-project write.
        $payloadProject = $model->projectId ?? null;
        if (is_string($payloadProject) && $payloadProject !== '' && $payloadProject !== (string) $doc->projectId) {
            return $this->reject($model, 'projectId', 'projectId must be the project of the doc.');
        }
        $model->projectId = (string) $doc->projectId;
        $settings = $this->findProjectai($model);
        if (!$settings || !projectaiBehavior::isOn($settings->enabled ?? null)) {
            return $this->reject($model, 'projectId', 'ai_disabled: AI is not enabled for the project of the doc.');
        }
        $agent = $this->findAgent((string) ($settings->agentId ?? ''));
        if (!$agent) {
            return $this->reject($model, 'projectId', 'ai_disabled: the project has no acting agent.');
        }

        global $currentUser;
        if ((string) ($currentUser->id ?? '') === '') {
            return $this->reject($model, 'requestedBy', 'A request needs a signed-in user.');
        }
        $mode = DocassistRunPolicy::modeOf($doc->aiMode ?? null);
        $decision = $this->runPolicy()->decide(
            $kind,
            $mode,
            (string) $currentUser->id,
            (string) $agent->userId,
            $model->requestedBy ?? null,
            (string) $doc->projectId,
            (string) $model->docId
        );
        if (!isset($decision['requestedBy'])) {
            return $this->reject($model, $decision['field'], $decision['message']);
        }
        $model->requestedBy = $decision['requestedBy'];
        $model->aiMode = $mode;
        $model->agentId = (string) $agent->id;
        $model->agentUserId = (string) $agent->userId;
        $model->status = $kind === DocassistRunPolicy::PROACTIVE ? 'running' : 'queued';
        $model->reason = null;
        $model->inputTokens = null;
        $model->outputTokens = null;
        $model->costUsd = null;
        $model->dateFinished = null;
        $this->applyLimits($model, $settings, $doc);
        return true;
    }

    /**
     * A request over one of the project's limits is still saved, as rejected with the limit's reason code, so usage
     * and abuse show up in one place; the limit hit is left on the model as limitHit for the response. A proactive run
     * is not a request a person made, so only the budgets apply to it, its doc's daily budget included (Docs D-016).
     *
     * @param  ModelInterface $model
     * @param  object         $settings The project's Projectai
     * @param  object         $doc      The request's doc
     * @return void
     */
    protected function applyLimits($model, $settings, $doc)
    {
        $proactive = $model->kind === DocassistRunPolicy::PROACTIVE;
        $hit = $this->limits()->check(
            $settings,
            (string) $model->requestedBy,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            !$proactive,
            $proactive ? $doc : null
        );
        if ($hit === null) {
            return;
        }
        $model->status = 'rejected';
        $model->reason = $hit['reason'];
        $model->dateFinished = gmdate('Y-m-d H:i:s');
        $model->limitHit = $hit;
    }

    /**
     * @return DocassistLimits
     */
    protected function limits()
    {
        return new DocassistLimits(null, $this->defaultDocBudgetUsd());
    }

    /**
     * The daily proactive budget of a doc without its own, from config/docs.php; null when none is set.
     *
     * @return float|null
     */
    protected function defaultDocBudgetUsd()
    {
        $di = \Phalcon\Di\Di::getDefault();
        $config = $di !== null && $di->has('config') ? $di->get('config')->get('docs') : null;
        $value = $config && isset($config->proactiveDailyBudgetUsd) ? trim((string) $config->proactiveDailyBudgetUsd) : '';
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    /**
     * @return DocassistRunPolicy
     */
    protected function runPolicy()
    {
        return new DocassistRunPolicy();
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $snapshot = $model->getSnapshotData();
        if (!is_array($snapshot)) {
            return $this->reject($model, 'id', 'The request cannot be checked.');
        }
        global $currentUser;
        if ((string) ($currentUser->id ?? '') === '' || (string) $currentUser->id !== (string) ($snapshot['agentUserId'] ?? '')) {
            return $this->reject($model, 'agentUserId', 'Only the acting agent can update a request.');
        }
        foreach (self::FIXED as $field) {
            if ((string) ($model->$field ?? '') !== (string) ($snapshot[$field] ?? '')) {
                return $this->reject($model, $field, $field . ' cannot be changed.');
            }
        }
        $from = (string) ($snapshot['status'] ?? '');
        if (!isset(self::TRANSITIONS[$from])) {
            return $this->reject($model, 'status', 'A ' . $from . ' request cannot change.');
        }
        $to = $model->status ?? null;
        if (!is_string($to) || ($to !== $from && !in_array($to, self::TRANSITIONS[$from], true))) {
            return $this->reject($model, 'status', 'The status cannot move from ' . $from . ' to ' . (is_string($to) ? $to : 'that value') . '.');
        }
        return $this->checkReason($model) && $this->checkUsage($model) && $this->stampFinished($model, $to);
    }

    /**
     * A prompt is required for ask and at most PROMPT_MAX characters; blank counts as none.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkPrompt($model)
    {
        $prompt = $model->prompt ?? null;
        if ($prompt !== null && !is_string($prompt)) {
            return $this->reject($model, 'prompt', 'prompt must be a string.');
        }
        if (is_string($prompt) && trim($prompt) === '') {
            $prompt = $model->prompt = null;
        }
        if ($prompt === null && $model->kind === 'ask') {
            return $this->reject($model, 'prompt', 'prompt is required for ask.');
        }
        if ($prompt !== null && mb_strlen($prompt) > self::PROMPT_MAX) {
            return $this->reject($model, 'prompt', 'prompt must be at most ' . self::PROMPT_MAX . ' characters.');
        }
        return true;
    }

    /**
     * blockIds is the person's selection for ask: a JSON list of 1 to BLOCK_IDS_MAX editor block ids (12 characters
     * of 0-9a-z). Only the format is checked here; the doc server checks the blocks exist. An empty list means no
     * selection and is stored as null. A review has no selection.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkBlockIds($model)
    {
        $ids = $model->blockIds ?? null;
        if (is_string($ids) && trim($ids) !== '') {
            $ids = json_decode($ids, true);
            if (!is_array($ids)) {
                return $this->reject($model, 'blockIds', 'blockIds must be a JSON list of block ids.');
            }
        }
        if ($ids === null || $ids === '' || $ids === []) {
            $model->blockIds = null;
            return true;
        }
        if (!is_array($ids) || !array_is_list($ids)) {
            return $this->reject($model, 'blockIds', 'blockIds must be a JSON list of block ids.');
        }
        if ($model->kind !== 'ask') {
            return $this->reject($model, 'blockIds', 'blockIds is only for ask.');
        }
        if (count($ids) > self::BLOCK_IDS_MAX) {
            return $this->reject($model, 'blockIds', 'blockIds must have at most ' . self::BLOCK_IDS_MAX . ' ids.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match(self::BLOCK_ID_PATTERN, $id) !== 1) {
                return $this->reject($model, 'blockIds', 'Each block id must be 12 characters of 0-9 and a-z.');
            }
        }
        $model->blockIds = json_encode($ids);
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkReason($model)
    {
        $reason = $model->reason ?? null;
        if ($reason !== null && (!is_string($reason) || mb_strlen($reason) > self::REASON_MAX)) {
            return $this->reject($model, 'reason', 'reason must be at most ' . self::REASON_MAX . ' characters.');
        }
        return true;
    }

    /**
     * Token counts are whole numbers of 0 or more, the cost a number of 0 or more; each may stay empty.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkUsage($model)
    {
        foreach (self::USAGE as $field) {
            $value = $model->$field ?? null;
            if ($value === null) {
                continue;
            }
            if (is_float($value) && floor($value) == $value) {
                $value = (int) $value;
            }
            $valid = is_int($value)
                ? ($value >= 0 && $value <= self::INT_MAX)
                : (is_string($value) && ctype_digit(trim($value)) && strlen(trim($value)) <= 10 && (int) $value <= self::INT_MAX);
            if (!$valid) {
                return $this->reject($model, $field, $field . ' must be a whole number of 0 or more.');
            }
            $model->$field = (int) $value;
        }
        $cost = $model->costUsd ?? null;
        if ($cost !== null) {
            if (!is_numeric($cost) || !is_finite((float) $cost) || (float) $cost < 0 || (float) $cost > self::COST_MAX) {
                return $this->reject($model, 'costUsd', 'costUsd must be a number of 0 or more.');
            }
            $model->costUsd = (float) $cost;
        }
        return true;
    }

    /**
     * Moving to a closed status finishes the request: dateFinished defaults to now.
     *
     * @param  ModelInterface $model
     * @param  string         $to
     * @return bool
     */
    protected function stampFinished($model, $to)
    {
        $given = $model->dateFinished ?? null;
        if ($given !== null && $given !== '' && (!is_string($given) || strtotime($given) === false)) {
            return $this->reject($model, 'dateFinished', 'dateFinished must be a date.');
        }
        if (in_array($to, self::CLOSED, true) && empty($model->dateFinished)) {
            $model->dateFinished = date('Y-m-d H:i:s');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return Doc|null
     */
    protected function findDoc($model)
    {
        $docId = $model->docId ?? null;
        if (!is_string($docId) || $docId === '') {
            return null;
        }
        $doc = Doc::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $docId],
        ]);
        return $doc ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @return Projectai|null
     */
    protected function findProjectai($model)
    {
        $row = Projectai::findFirst([
            'conditions' => 'projectId = :projectId: AND deleted = false',
            'bind' => ['projectId' => $model->projectId],
        ]);
        return $row ?: null;
    }

    /**
     * @param  string $agentId
     * @return Agent|null
     */
    protected function findAgent($agentId)
    {
        if ($agentId === '') {
            return null;
        }
        $agent = Agent::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $agentId],
        ]);
        return $agent ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $field
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $field, $message)
    {
        $model->appendMessage(new Message($message, $field, 'InvalidValue'));
        return false;
    }
}
