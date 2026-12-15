<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Checks a dry run's request (Workflows D-014) and builds what the `workflow.dryrun` job needs, so the job never reads
 * anything under the caller's rights. The workflow and its source (`draft`, or the id of one of its versions) must
 * exist; the sample is a JSON object naming a record (`entityType`, `entityId`, `changes`, `projectId`, `triggerNodeId`)
 * or an outbox event (`eventId`, `triggerNodeId`); the outcomes are a JSON object of node id => port or
 * {port, outputs}. The payload the trigger would carry is built from the sample through DryRunSample, which leaves out
 * the fields the caller may not read; `assertProject` then checks the caller may see its project.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunRequest
{
    /**
     * The source of a dry run of the draft.
     */
    public const DRAFT = 'draft';

    /**
     * @var DryRunSample
     */
    private $samples;

    /**
     * @var WorkflowGraphReader
     */
    private $drafts;

    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @param DryRunSample              $samples  Builds the payload of the sample.
     * @param WorkflowGraphReader|null  $drafts
     * @param WorkflowVersionGraph|null $versions
     */
    public function __construct(DryRunSample $samples, ?WorkflowGraphReader $drafts = null, ?WorkflowVersionGraph $versions = null)
    {
        $this->samples = $samples;
        $this->drafts = $drafts ?: new WorkflowGraphReader();
        $this->versions = $versions ?: new WorkflowVersionGraph();
    }

    /**
     * @param  string $workflowId
     * @param  mixed  $source   `draft` or a version id.
     * @param  mixed  $sample   An object, or its JSON.
     * @param  mixed  $outcomes An object, or its JSON; none when empty.
     * @return array sample (JSON), outcomes (JSON), payload (JSON), projectId
     * @throws DryRunRefusal
     */
    public function prepare($workflowId, $source, $sample, $outcomes)
    {
        $workflow = $this->drafts->workflow($workflowId);
        if ($workflow === null) {
            throw new DryRunRefusal("Workflow {$workflowId} does not exist.", 404);
        }
        $source = is_scalar($source) ? trim((string) $source) : '';
        if ($source === '') {
            throw new DryRunRefusal("source must be '" . self::DRAFT . "' or a version id.", 422);
        }
        $draft = $source === self::DRAFT;
        $nodes = $draft ? $this->drafts->nodes($workflowId) : $this->versions->nodes($source);
        if (!$draft && ($nodes === [] || !$this->versionBelongs($source, $workflowId))) {
            throw new DryRunRefusal("Version {$source} of workflow {$workflowId} does not exist.", 404);
        }
        $sample = self::object('sample', $sample);
        $outcomes = self::object('outcomes', $outcomes);
        if ($sample === []) {
            throw new DryRunRefusal('sample is required: name a record or an event.', 422);
        }

        $triggerId = WorkflowDryRun::trigger($nodes, self::text($sample, 'triggerNodeId'));
        $trigger = null;
        foreach ($nodes as $node) {
            if ((string) $node['id'] === $triggerId) {
                $trigger = $node;
            }
        }
        $eventId = self::text($sample, 'eventId');
        $payload = $eventId !== null
            ? $this->samples->outboxEvent($trigger, $eventId, $workflow['kind'] ?? null)
            : $this->samples->record(
                $trigger,
                self::text($sample, 'entityType'),
                self::text($sample, 'entityId'),
                isset($sample['changes']) && is_array($sample['changes']) ? $sample['changes'] : [],
                self::text($sample, 'projectId')
            );
        $payload['triggerNodeId'] = $triggerId;

        return [
            'sample' => json_encode($sample),
            'outcomes' => json_encode((object) $outcomes),
            'payload' => json_encode($payload),
            'projectId' => isset($payload['projectId']) && $payload['projectId'] !== '' ? (string) $payload['projectId'] : null,
        ];
    }

    /**
     * Whether the version is one of the workflow's.
     *
     * @param  string $versionId
     * @param  string $workflowId
     * @return bool
     */
    private function versionBelongs($versionId, $workflowId)
    {
        return \Gaia\MVC\Models\Workflowversion::findFirst([
            'conditions' => 'id = :id: AND workflowId = :workflowId:',
            'bind' => ['id' => $versionId, 'workflowId' => $workflowId],
        ]) !== false;
    }

    /**
     * @param  string $name
     * @param  mixed  $value
     * @return array
     * @throws DryRunRefusal When the value is not a JSON object.
     */
    private static function object($name, $value)
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($decoded) || ($decoded !== [] && array_keys($decoded) === range(0, count($decoded) - 1))) {
            throw new DryRunRefusal("{$name} must be a JSON object.", 422);
        }

        return $decoded;
    }

    /**
     * @param  array  $values
     * @param  string $name
     * @return string|null
     */
    private static function text(array $values, $name)
    {
        return isset($values[$name]) && is_scalar($values[$name]) && trim((string) $values[$name]) !== ''
            ? trim((string) $values[$name])
            : null;
    }
}
