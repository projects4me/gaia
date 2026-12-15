<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The sub-process and loop-over steps of a dry run (WorkflowDryRun): the called workflow is checked as a real call
 * checks it (SubProcessCall::target, checkInputs: pinned, Active, covering the project, a called trigger taking these
 * inputs), then its pinned version is dry-run in place of starting a run, once, or once per item for a loop. The
 * step goes on as the real step resumes: by `done` with the called trigger's declared outputs (a loop: the list of
 * each item's outputs), or by `failed` with `error.message` (SubProcessReturn, LoopProgress). A call deeper than the
 * cascade depth limit fails the step, as LoopGuard refuses it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunCalls
{
    /**
     * The effect of a sub-process step: the dry run of the workflow it calls.
     */
    public const CALL = 'call';

    /**
     * The effect of a loop-over step: the dry run of the called workflow for each item.
     */
    public const LOOP = 'loop';

    /**
     * @var SubProcessCall
     */
    private $calls;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var int
     */
    private $maxItems;

    /**
     * @var int
     */
    private $maxDepth;

    /**
     * @param SubProcessCall     $calls       Checks the called workflow.
     * @param ExpressionResolver $expressions Resolves the inputs, items and outputs.
     * @param int                $maxItems    RuntimeConfig::loopMaxItems
     * @param int                $maxDepth    CascadeLimits::maxDepth
     */
    public function __construct(SubProcessCall $calls, ExpressionResolver $expressions, int $maxItems, int $maxDepth)
    {
        $this->calls = $calls;
        $this->expressions = $expressions;
        $this->maxItems = $maxItems;
        $this->maxDepth = $maxDepth;
    }

    /**
     * Dry-runs the workflow a sub-process step calls.
     *
     * @param  array      $config  The node's config: workflowId, inputs.
     * @param  RunContext $context The calling run at the step.
     * @param  callable   $child   fn(string $workflowId, string $versionId, array $payload): array the dry run's result
     *                             (WorkflowDryRun: status, error, answer, ...).
     * @return array [port, outputs, effect]
     * @throws WorkflowStepException When the call is refused.
     */
    public function subProcess(array $config, RunContext $context, callable $child)
    {
        $workflowId = isset($config['workflowId']) ? (string) $config['workflowId'] : '';
        list($pin, $trigger, $workflow) = $this->calls->target($workflowId, $context);
        $given = self::map($config['inputs'] ?? []);
        $this->calls->checkInputs($trigger, array_keys($given));
        $inputs = [];
        foreach ($given as $name => $setting) {
            $inputs[$name] = $this->expressions->resolve($setting, $context->values(), TransformContext::forRun($context));
        }
        $payload = $this->payload($context, $inputs, $workflow);
        $run = $child($workflowId, (string) $pin['id'], $payload);
        list($completed, $outputs, $error) = $this->ended($run, $trigger, $payload);
        $effect = [
            'type' => self::CALL,
            'workflowId' => $workflowId,
            'versionId' => (string) $pin['id'],
            'version' => (int) $pin['number'],
            'run' => $run,
        ];

        return $completed
            ? [NodeKindCatalog::SUB_PROCESS_DONE, $outputs, $effect]
            : [NodeKindCatalog::SUB_PROCESS_FAILED, ['error' => ['message' => $error]], $effect];
    }

    /**
     * Dry-runs the workflow a loop-over step calls, once per item, one item after the other.
     *
     * @param  array      $config  The node's config: items, workflowId, mode, maxParallel.
     * @param  RunContext $context The run at the step.
     * @param  callable   $child   As for subProcess.
     * @return array [port, outputs, effect]
     * @throws WorkflowStepException When the items are not a list, are too many, or the call is refused.
     */
    public function loop(array $config, RunContext $context, callable $child)
    {
        $items = $this->expressions->resolve($config['items'] ?? null, $context->values(), TransformContext::forRun($context));
        if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            throw new WorkflowStepException('The loop\'s items are not a list.');
        }
        $count = count($items);
        if ($count > $this->maxItems) {
            throw new WorkflowStepException("The loop has {$count} items; at most {$this->maxItems} may run.");
        }
        $workflowId = isset($config['workflowId']) ? (string) $config['workflowId'] : '';
        list($pin, $trigger, $workflow) = $this->calls->target($workflowId, $context);
        $this->calls->checkInputs($trigger, LoopOverConfig::INPUTS);

        $runs = [];
        $outputs = [];
        $failed = [];
        foreach ($items as $index => $item) {
            $payload = $this->payload($context, ['item' => $item, 'index' => $index], $workflow);
            $payload[SubProcessCall::KEY]['index'] = $index;
            $runs[] = $run = $child($workflowId, (string) $pin['id'], $payload);
            list($completed, $itemOutputs, $error) = $this->ended($run, $trigger, $payload);
            $outputs[] = $completed ? $itemOutputs : null;
            if (!$completed) {
                $failed[$index] = $error;
            }
        }
        $effect = [
            'type' => self::LOOP,
            'workflowId' => $workflowId,
            'versionId' => (string) $pin['id'],
            'version' => (int) $pin['number'],
            'count' => $count,
            'mode' => LoopOverConfig::mode($config),
            'runs' => $runs,
        ];
        if ($failed === []) {
            return [NodeKindCatalog::SUB_PROCESS_DONE, [LoopOver::OUTPUTS => $outputs], $effect];
        }
        reset($failed);
        $first = key($failed);
        $message = count($failed) . " of {$count} items failed; item {$first}: {$failed[$first]}";

        return [
            NodeKindCatalog::SUB_PROCESS_FAILED,
            [LoopOver::OUTPUTS => $outputs, 'error' => ['message' => $message]],
            $effect,
        ];
    }

    /**
     * The called run's payload, as SubProcessCall::run builds it, one level deeper in the chain.
     *
     * @param  RunContext $context
     * @param  array      $inputs
     * @param  array      $workflow The called workflow, as SubProcessCall::target returns it.
     * @return array
     * @throws WorkflowStepException When the D-003 rules refuse the call (depth, self-trigger), as SubProcessCall::run.
     */
    private function payload(RunContext $context, array $inputs, array $workflow)
    {
        $depth = LoopGuard::depth($context->payload) + 1;
        $chain = isset($context->payload[LoopGuard::KEY]) && is_array($context->payload[LoopGuard::KEY])
            ? $context->payload[LoopGuard::KEY] : [];
        $workflowIds = isset($chain['workflowIds']) && is_array($chain['workflowIds']) ? $chain['workflowIds'] : [];
        $workflowIds[] = (string) $context->workflow['id'];
        $carried = ['depth' => $depth, 'workflowIds' => $workflowIds];
        $refusal = (new LoopGuard($this->maxDepth))
            ->refusal(['allowWorkflowTriggers' => true] + $workflow, [LoopGuard::KEY => $carried]);
        if ($refusal !== null) {
            throw new WorkflowStepException("The called workflow was not started ({$refusal}).");
        }

        $payload = [
            'eventName' => NodeKindCatalog::CALLED,
            'eventId' => (string) $context->step['id'],
            'projectId' => $context->projectId(),
            SubProcessCall::INPUTS => $inputs,
            LoopGuard::KEY => $carried,
            SubProcessCall::KEY => ['runId' => $context->runId, 'stepId' => (string) $context->step['id']],
        ];
        if (isset($context->payload['resource']) && is_array($context->payload['resource'])) {
            $payload['resource'] = $context->payload['resource'];
        }

        return $payload;
    }

    /**
     * How a called dry run ended, as the calling step reads it (SubProcessReturn::ended).
     *
     * @param  array $run     The called dry run's result.
     * @param  array $trigger The called trigger node: its config declares the outputs.
     * @param  array $payload The called run's payload.
     * @return array [completed, outputs, error message]
     */
    private function ended(array $run, array $trigger, array $payload)
    {
        if ($run['status'] !== RunStatus::COMPLETED) {
            $error = isset($run['error']) && $run['error'] !== '' ? (string) $run['error'] : SubProcessReturn::FAILED_MESSAGE;

            return [false, [], $error];
        }
        $values = $payload + ['run' => ['id' => (string) $run['runId']]];
        if ($run['answer'] !== null) {
            $values['step'] = $run['answer'];
        }
        $outputs = [];
        try {
            foreach (self::map($trigger['config']['outputs'] ?? []) as $name => $setting) {
                $outputs[$name] = $this->expressions->resolve($setting, $values);
            }
        } catch (\Throwable $e) {
            return [false, [], 'The called workflow\'s outputs could not be read: ' . $e->getMessage()];
        }

        return [true, $outputs, null];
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
}
