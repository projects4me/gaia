<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockLifecycle;
use Gaia\Libraries\Agents\Blocks\AgentBlockReferences;
use Gaia\Libraries\Agents\Blocks\AgentBlockText;
use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;
use Gaia\Libraries\Agents\Blocks\AgentEvents;
use Gaia\Libraries\Agents\Blocks\BlockClassifier;
use Gaia\Libraries\Agents\Blocks\BlockRetryPolicy;
use Gaia\Libraries\Agents\Blocks\BlockSignature;
use Gaia\Libraries\Agents\RuntimeAgents;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Checks and completes an agent block (Agent runtime D-001).
 *
 * A report (create) comes from a runtime (the stamped `serviceClientId`) for an agent it serves, on a live issue,
 * with a known step and a signature (or a detail to take it from). The behaviour masks and cuts the detail,
 * normalises the signature (BlockSignature, D-002) and derives signatureHash from it, keeps a valid class the runtime
 * sent or classifies the block (BlockClassifier, D-002), derives projectId from the issue, status open, retryCount 0
 * and the block times, and clears what only a later change sets (nextRetryAt, resolution). A change (update) is checked against the stored row read under lock,
 * and may not touch what identifies the block or anything of a resolved block; a status
 * move must be allowed by AgentBlockLifecycle; resolving needs a resolution (and the resolving issue for
 * fixed_by_issue) and stamps resolvedAt; entering retry_due or retrying from another status counts a retry. After the
 * save, the report writes a blocked event and each status move its own (AgentEvents), in the save's transaction.
 *
 * Retries (D-004): a block that is reported, or moves back to open, gets its next retry from BlockRetryPolicy
 * (nextRetryAt, null when it is escalated instead), and after the save its retry timer is queued in the same
 * transaction.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class agentblockBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Fields a change may not alter.
     */
    private const FIXED_FIELDS = ['issueId', 'projectId', 'agentId', 'step', 'signature', 'signatureHash', 'firstBlockedAt'];

    /**
     * Fields a change may set; once a block is resolved none of them may change.
     */
    private const CHANGEABLE_FIELDS = [
        'status', 'reason', 'detail', 'class', 'blockerIssueId', 'retryCount', 'lastBlockedAt', 'nextRetryAt',
        'resolvedAt', 'resolution', 'resolvedByIssueId',
    ];

    /**
     * The status each block had before its change, by model object id, for the event after the save.
     *
     * @var array
     */
    private $previousStatus = [];

    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        switch ($eventType) {
            case 'beforeValidationOnCreate':
                return $this->checkReport($model);
            case 'beforeValidationOnUpdate':
                return $this->checkChange($model, $this->storedState($model));
            case 'afterCreate':
                $this->events()->record($model, V::EVENT_BLOCKED, (string) $model->agentId, $model->reason ?? null);
                $this->retryPolicy()->queue($model, $this->now());
                return null;
            case 'afterUpdate':
                $this->recordMove($model);
                return null;
        }

        return null;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkReport($model)
    {
        $text = $this->text();
        $clientId = $text->id($model->serviceClientId ?? null);
        if ($clientId === '') {
            return $this->reject($model, 'agentId', 'Only a runtime reports an agent block.');
        }
        $agentId = $text->id($model->agentId ?? null);
        if (!$this->runtimeAgents()->serves($clientId, $agentId)) {
            return $this->reject($model, 'agentId', 'agentId must be an agent this runtime serves.');
        }
        $issueId = $text->id($model->issueId ?? null);
        $projectId = $this->references()->projectOfIssue($issueId);
        if ($projectId === null) {
            return $this->reject($model, 'issueId', 'issueId must be an existing issue.');
        }
        if (!in_array($model->step ?? null, V::STEPS, true)) {
            return $this->reject($model, 'step', 'step must be one of ' . implode(', ', V::STEPS) . '.');
        }
        $detail = $text->detail($model->detail ?? null);
        $reported = $model->signature ?? null;
        $signatures = $this->signatures();
        $signature = $signatures->normalise($reported) ?? $signatures->normalise($detail);
        if ($signature === null) {
            return $this->reject($model, 'signature', 'signature is required.');
        }
        $class = $this->reportedClass($model, $reported, $detail);
        if ($class === null) {
            return false;
        }
        if (!$this->checkIssueField($model, 'blockerIssueId')) {
            return false;
        }

        $now = $this->now()->format('Y-m-d H:i:s');
        $model->agentId = $agentId;
        $model->issueId = $issueId;
        $model->projectId = $projectId;
        $model->signature = $signature;
        $model->signatureHash = $signatures->hash($signature);
        $model->reason = $text->reason($model->reason ?? null);
        $model->detail = $detail;
        $model->class = $class;
        $model->status = V::STATUS_OPEN;
        $model->retryCount = 0;
        $model->firstBlockedAt = $now;
        $model->lastBlockedAt = $now;
        $model->resolvedAt = null;
        $model->resolution = null;
        $model->resolvedByIssueId = null;
        $model->deleted = 0;
        $model->nextRetryAt = $this->retryPolicy()->nextRetryAt($model, $this->now());

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @param  array          $snapshot
     * @return bool
     */
    protected function checkChange($model, array $snapshot)
    {
        foreach (self::FIXED_FIELDS as $field) {
            if (array_key_exists($field, $snapshot) && (string) ($model->$field ?? '') !== (string) $snapshot[$field]) {
                return $this->reject($model, $field, "{$field} of an agent block cannot be changed.");
            }
        }
        $from = (string) ($snapshot['status'] ?? '');
        $to = (string) ($model->status ?? '');
        $this->previousStatus[spl_object_id($model)] = $from;
        if ($from !== $to && !$this->lifecycle()->canMove($from, $to)) {
            return $this->reject($model, 'status', "An agent block cannot move from {$from} to {$to}.");
        }
        if ($from === V::STATUS_RESOLVED && $this->changedSince($model, $snapshot)) {
            return $this->reject($model, 'resolution', 'A resolved agent block cannot be changed.');
        }
        if (($model->class ?? null) !== null && !$this->isClass($model->class)) {
            return $this->reject($model, 'class', $this->classMessage());
        }
        if (!$this->checkIssueField($model, 'blockerIssueId') || !$this->checkTime($model, 'nextRetryAt')) {
            return false;
        }
        $text = $this->text();
        $model->reason = $text->reason($model->reason ?? null);
        $model->detail = $text->detail($model->detail ?? null);
        $model->retryCount = (int) ($snapshot['retryCount'] ?? 0) + ($this->lifecycle()->startsRetry($from, $to) ? 1 : 0);
        if ($to === V::STATUS_OPEN && $from !== $to) {
            $model->nextRetryAt = $this->retryPolicy()->nextRetryAt($model, $this->now());
        }

        if ($to === V::STATUS_RESOLVED) {
            return $from === $to ? true : $this->resolve($model);
        }
        if (($model->resolution ?? null) !== null || ($model->resolvedByIssueId ?? null) !== null) {
            return $this->reject($model, 'resolution', 'Only a resolved agent block has a resolution.');
        }

        return true;
    }

    /**
     * The class of a report: the one the runtime sent, when it is a block class (refused otherwise), else the one
     * BlockClassifier gives the reason, the reported signature and the detail.
     *
     * @param  ModelInterface $model
     * @param  mixed          $reported The signature as reported, before it was normalised.
     * @param  string|null    $detail   The masked detail.
     * @return string|null null when the sent class is refused (the message says why)
     */
    protected function reportedClass($model, $reported, ?string $detail)
    {
        $sent = $model->class ?? null;
        $sent = is_scalar($sent) ? trim((string) $sent) : $sent;
        if ($sent === null || $sent === '') {
            $reason = is_scalar($model->reason ?? null) ? (string) $model->reason : null;
            return $this->classifier()->classify($reason, is_scalar($reported) ? (string) $reported : null, $detail);
        }
        if ($this->isClass($sent)) {
            return $sent;
        }
        $this->reject($model, 'class', $this->classMessage());

        return null;
    }

    /**
     * @param  mixed $value
     * @return bool true when the value is one of the block classes
     */
    private function isClass($value)
    {
        return in_array($value, V::CLASSES, true);
    }

    /**
     * @return string
     */
    private function classMessage()
    {
        return 'class must be one of ' . implode(', ', V::CLASSES) . '.';
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function resolve($model)
    {
        $resolution = $model->resolution ?? null;
        if (!in_array($resolution, V::RESOLUTIONS, true)) {
            return $this->reject($model, 'resolution', 'resolution must be one of ' . implode(', ', V::RESOLUTIONS) . '.');
        }
        if ($resolution === V::RESOLUTION_FIXED_BY_ISSUE && trim((string) ($model->resolvedByIssueId ?? '')) === '') {
            return $this->reject($model, 'resolvedByIssueId', 'resolvedByIssueId is required for fixed_by_issue.');
        }
        if (!$this->checkIssueField($model, 'resolvedByIssueId')) {
            return false;
        }
        $model->resolvedAt = gmdate('Y-m-d H:i:s');
        $model->nextRetryAt = null;

        return true;
    }

    /**
     * Whether the change sets any field to a value other than the stored one.
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot
     * @return bool
     */
    protected function changedSince($model, array $snapshot)
    {
        foreach (self::CHANGEABLE_FIELDS as $field) {
            if (array_key_exists($field, $snapshot) && (string) ($model->$field ?? '') !== (string) $snapshot[$field]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored block a change is checked against: the row read under lock in the save's transaction, so two
     * changes at once (or a change and a repeat report) are checked one after the other, not against the same old
     * values; the model's snapshot when there is no row.
     *
     * @param  ModelInterface $model
     * @return array
     */
    protected function storedState($model)
    {
        $state = $this->references()->lockedState($this->text()->id($model->id ?? null));

        return $state ?? (array) $model->getSnapshotData();
    }

    /**
     * An optional time: empty is stored as null, otherwise it must be a date and time.
     *
     * @param  ModelInterface $model
     * @param  string         $field
     * @return bool
     */
    protected function checkTime($model, $field)
    {
        $value = $this->text()->id($model->$field ?? null);
        if ($value === '') {
            $model->$field = null;
            return true;
        }
        $time = strtotime($value);
        if ($time === false) {
            return $this->reject($model, $field, "{$field} must be a date and time.");
        }
        $model->$field = gmdate('Y-m-d H:i:s', $time);

        return true;
    }

    /**
     * An optional issue reference: empty is stored as null, otherwise it must be a live issue.
     *
     * @param  ModelInterface $model
     * @param  string         $field
     * @return bool
     */
    protected function checkIssueField($model, $field)
    {
        $value = $this->text()->id($model->$field ?? null);
        if ($value === '') {
            $model->$field = null;
            return true;
        }
        if ($this->references()->projectOfIssue($value) === null) {
            return $this->reject($model, $field, "{$field} must be an existing issue.");
        }
        $model->$field = $value;

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return void
     */
    protected function recordMove($model)
    {
        $key = spl_object_id($model);
        $from = $this->previousStatus[$key] ?? null;
        unset($this->previousStatus[$key]);
        $to = (string) ($model->status ?? '');
        if ($from === null || $from === $to) {
            return;
        }
        $kind = $this->lifecycle()->eventKind($from, $to);
        if ($kind !== null) {
            $note = $kind === V::EVENT_RESOLVED ? ($model->resolution ?? null) : ($model->reason ?? null);
            $this->events()->record($model, $kind, (string) $model->agentId, $note);
        }
        if ($to === V::STATUS_OPEN) {
            $this->retryPolicy()->queue($model, $this->now());
        }
    }

    /**
     * @return AgentBlockText
     */
    protected function text(): AgentBlockText
    {
        return new AgentBlockText();
    }

    /**
     * @return BlockSignature
     */
    protected function signatures(): BlockSignature
    {
        return new BlockSignature($this->text());
    }

    /**
     * @return BlockClassifier
     */
    protected function classifier(): BlockClassifier
    {
        return BlockClassifier::fromConfig();
    }

    /**
     * @return AgentBlockLifecycle
     */
    protected function lifecycle(): AgentBlockLifecycle
    {
        return new AgentBlockLifecycle();
    }

    /**
     * @return BlockRetryPolicy
     */
    protected function retryPolicy(): BlockRetryPolicy
    {
        return BlockRetryPolicy::fromLimits();
    }

    /**
     * @return \DateTimeImmutable
     */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * @return AgentBlockReferences
     */
    protected function references(): AgentBlockReferences
    {
        return new AgentBlockReferences();
    }

    /**
     * @return RuntimeAgents
     */
    protected function runtimeAgents(): RuntimeAgents
    {
        return new RuntimeAgents();
    }

    /**
     * @return AgentEvents
     */
    protected function events(): AgentEvents
    {
        return new AgentEvents();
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
