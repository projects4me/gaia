<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Carries out a sub-process step (Workflows D-011): checks the call and asks for the called run to be launched with
 * the step's wait (RunContext::requestCall; WorkflowStepJob launches it in the step's transaction). The called
 * workflow runs the version pinned on the calling run when it started (SubProcessPins); it must still be Active,
 * cover the run's project and start with a `called` trigger whose declared inputs are the ones the step passes. The
 * loop rules of D-003 apply as to a run another run caused (self-trigger limit, depth, chain budget), except the
 * opt-in to triggers from workflows: a called workflow is meant to be called. A refused call fails the step
 * (non_retryable), which then takes its error port or fails the run.
 *
 * The called run is a run of the event `called` whose id is the calling step's id, so a step launches it once. Its
 * payload holds `inputs` (name => value), the calling record as `resource` and `projectId`, the runs that led to it
 * (LoopGuard::KEY) and KEY: the calling run and step and the outputs its trigger declares (SubProcessReturn).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessCall
{
    /**
     * The payload key of a called run that names its caller.
     */
    public const KEY = 'call';

    /**
     * The payload key of a called run's inputs.
     */
    public const INPUTS = 'inputs';

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @var WorkflowGraphSource
     */
    private $versions;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var LoopGuard
     */
    private $guard;

    /**
     * @var AdapterInterface|null Gaia's shared `db` when null: the connection of the step's transaction.
     */
    private $db;

    /**
     * @param WorkflowGraphReader|null     $graph       Reads the called workflow.
     * @param WorkflowGraphSource|null     $versions    The published versions.
     * @param ExpressionResolver|null      $expressions Resolves the inputs.
     * @param AdapterInterface|null        $db          Reads the chain and its budget.
     * @param LoopGuard|null               $guard
     */
    public function __construct(
        ?WorkflowGraphReader $graph = null,
        ?WorkflowGraphSource $versions = null,
        ?ExpressionResolver $expressions = null,
        ?AdapterInterface $db = null,
        ?LoopGuard $guard = null
    ) {
        $this->graph = $graph ?: new WorkflowGraphReader();
        $this->versions = $versions ?: new WorkflowVersionGraph();
        $this->expressions = $expressions ?: new ExpressionResolver((new UserSelector())->functions());
        $this->db = $db;
        $this->guard = $guard ?: new LoopGuard();
    }

    /**
     * Checks the call and requests its run on the context.
     *
     * @param  array      $config  The sub-process node's config: workflowId, inputs.
     * @param  RunContext $context The calling run, at the sub-process step.
     * @return array The step's outputs: `call` {workflowId, versionId, version}.
     * @throws WorkflowStepException When the call is refused.
     */
    public function prepare(array $config, RunContext $context)
    {
        $workflowId = isset($config['workflowId']) ? (string) $config['workflowId'] : '';
        $pin = $context->pins[$workflowId] ?? null;
        if (!is_array($pin) || empty($pin['id'])) {
            throw new WorkflowStepException('The called workflow had no active version when this run started.');
        }
        $workflow = $this->graph->workflow($workflowId);
        if ($workflow === null) {
            throw new WorkflowStepException('The called workflow no longer exists.');
        }
        if ($workflow['status'] !== WorkflowStatus::ACTIVE) {
            throw new WorkflowStepException('The called workflow is not active.');
        }
        if (!WorkflowScope::covers($workflow['scope'], $context->projectId())) {
            throw new WorkflowStepException('The called workflow does not cover the project of this run.');
        }
        $trigger = $this->trigger((string) $pin['id']);
        $inputs = $this->inputs($config, $trigger, $context);

        $carried = (new OriginRunChain($this->db()))->carried($this->guard->origin($context)->toArray());
        $refusal = $this->guard->refusal(['allowWorkflowTriggers' => true] + $workflow, [LoopGuard::KEY => $carried]);
        $chain = LoopGuard::root([LoopGuard::KEY => $carried]);
        if ($refusal === null && (new ChainBudget($this->db()))->exhausted($chain)) {
            $refusal = LoopGuard::CHAIN_BUDGET;
        }
        if ($refusal !== null) {
            throw new WorkflowStepException("The called workflow was not started ({$refusal}).");
        }

        $payload = [
            'eventName' => NodeKindCatalog::CALLED,
            'eventId' => (string) $context->step['id'],
            'projectId' => $context->projectId(),
            self::INPUTS => $inputs,
            LoopGuard::KEY => $carried,
            self::KEY => [
                'runId' => $context->runId,
                'stepId' => (string) $context->step['id'],
                'outputs' => self::map($trigger['config']['outputs'] ?? []),
            ],
        ];
        $subject = $context->subject();
        if (isset($context->payload['resource']) && is_array($context->payload['resource'])) {
            $payload['resource'] = $context->payload['resource'];
        }
        $context->requestCall([
            'workflowId' => $workflowId,
            'workflowVersion' => (int) $pin['number'],
            'workflowVersionId' => (string) $pin['id'],
            'triggerNodeId' => (string) $trigger['id'],
            'eventName' => NodeKindCatalog::CALLED,
            'eventId' => (string) $context->step['id'],
            'entityType' => $subject === null ? null : $context->payload['resource']['type'],
            'entityId' => $subject === null ? null : $subject[1],
            'projectId' => $context->projectId(),
            'parentRunId' => $context->runId,
            'chain' => $chain,
            'depth' => (int) ($carried['depth'] ?? 0),
            'inputs' => $payload,
        ]);

        return [
            self::KEY => ['workflowId' => $workflowId, 'versionId' => (string) $pin['id'], 'version' => (int) $pin['number']],
        ];
    }

    /**
     * The caller a called run names in its payload.
     *
     * @param  array $payload The run's inputs.
     * @return array|null runId, stepId, outputs (name => setting); null when no sub-process called the run.
     */
    public static function callOf(array $payload)
    {
        $call = $payload[self::KEY] ?? null;
        if (($payload['eventName'] ?? null) !== NodeKindCatalog::CALLED || !is_array($call)
            || empty($call['stepId']) || !is_scalar($call['stepId'])) {
            return null;
        }

        return [
            'runId' => (string) ($call['runId'] ?? ''),
            'stepId' => (string) $call['stepId'],
            'outputs' => self::map($call['outputs'] ?? []),
        ];
    }

    /**
     * The called trigger of the version.
     *
     * @param  string $versionId
     * @return array The node.
     * @throws WorkflowStepException When the version does not start with a called trigger.
     */
    private function trigger($versionId)
    {
        $trigger = SubProcessConfig::calledTrigger($this->versions->nodes($versionId));
        if ($trigger === null) {
            throw new WorkflowStepException('The called workflow does not start with a called trigger.');
        }

        return $trigger;
    }

    /**
     * The step's inputs, resolved, once they are the ones the trigger declares.
     *
     * @param  array      $config
     * @param  array      $trigger
     * @param  RunContext $context
     * @return array name => value
     * @throws WorkflowStepException When they are not the declared ones.
     */
    private function inputs(array $config, array $trigger, RunContext $context)
    {
        $given = self::map($config['inputs'] ?? []);
        $declared = SubProcessConfig::names($trigger['config']['inputs'] ?? []);
        if (!SubProcessConfig::inputsMatch($declared, array_keys($given))) {
            throw new WorkflowStepException(
                'The inputs do not match the called workflow\'s: it takes '
                . ($declared === [] ? 'none' : implode(', ', $declared)) . '.'
            );
        }
        $inputs = [];
        foreach ($given as $name => $setting) {
            $inputs[$name] = $this->expressions->resolve($setting, $context->values());
        }

        return $inputs;
    }

    /**
     * A name => setting map from config; empty when it is not one.
     *
     * @param  mixed $value
     * @return array
     */
    private static function map($value)
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $name => $setting) {
            if (is_string($name)) {
                $map[$name] = $setting;
            }
        }

        return $map;
    }

    /**
     * @return AdapterInterface
     */
    private function db()
    {
        if ($this->db === null) {
            $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        }

        return $this->db;
    }
}
