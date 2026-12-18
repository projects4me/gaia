<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\RecordLimitScopes;

/**
 * Starts a loop-over step (Workflows D-012): resolves its items, refuses a list longer than the configured maximum
 * before any child run starts, checks the called workflow as a sub-process's (SubProcessCall: pinned, Active, in the
 * run's project, a called trigger declaring exactly `item` and `index`, the D-003 rules) and asks for the first child
 * runs: one when sequential, up to the step's in-flight bound when parallel. The step then waits; each child's end
 * starts the next (LoopProgress). An empty list goes on by `done` at once with no outputs.
 *
 * The step's outputs hold `loop`: the called workflow and version, `count`, `mode`, `maxParallel`, and while the
 * step waits `items`, `next` (the index of the next item to start), `results` (index => {outputs} or {error}) and
 * `call` (the child run every child is built from, see child).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoopOver
{
    /**
     * The step outputs key of the loop's state.
     */
    public const KEY = 'loop';

    /**
     * The outputs key of the list of the child runs' outputs.
     */
    public const OUTPUTS = 'outputs';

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
    private $maxParallel;

    /**
     * @var LimitResolver|null
     */
    private $limits;

    /**
     * @var RecordLimitScopes|null
     */
    private $scopes;

    /**
     * @param SubProcessCall     $calls       Checks the called workflow and builds the child runs.
     * @param ExpressionResolver $expressions Resolves the items.
     * @param int                $maxItems    RuntimeConfig::loopMaxItems
     * @param int                $maxParallel RuntimeConfig::loopMaxParallel
     * @param LimitResolver|null $limits      When given, the item cap is workflow.itemsPerRun with the running
     *                                        workflow's and its workspace's overrides; otherwise $maxItems.
     * @param RecordLimitScopes|null $scopes  Builds the running workflow's scope; one is created when $limits is given.
     */
    public function __construct(
        SubProcessCall $calls,
        ExpressionResolver $expressions,
        int $maxItems,
        int $maxParallel,
        ?LimitResolver $limits = null,
        ?RecordLimitScopes $scopes = null
    ) {
        $this->limits = $limits;
        $this->scopes = $scopes ?? ($limits !== null ? new RecordLimitScopes() : null);
        $this->calls = $calls;
        $this->expressions = $expressions;
        $this->maxItems = $maxItems;
        $this->maxParallel = $maxParallel;
    }

    /**
     * The most items a loop in the context's workflow may run: the effective workflow.itemsPerRun for that workflow.
     *
     * @param  RunContext $context
     * @return int
     */
    private function maxItemsFor(RunContext $context): int
    {
        if ($this->limits === null) {
            return $this->maxItems;
        }
        $id = (string) ($context->workflow['id'] ?? '');
        $scope = $this->scopes->scopes(LimitDefinition::LAYER_WORKFLOW, [$id])[$id] ?? LimitScope::system();

        return (int) $this->limits->effective('workflow.itemsPerRun', $scope);
    }

    /**
     * Checks the loop and requests its first child runs on the context.
     *
     * @param  array      $config  The node's config: items, workflowId, mode, maxParallel.
     * @param  RunContext $context The run, at the loop step.
     * @return array [port: `done` for an empty list, else null (the step waits), outputs]
     * @throws WorkflowStepException When the items are not a list, are too many, or the call is refused.
     */
    public function prepare(array $config, RunContext $context)
    {
        $items = $this->expressions->resolve($config['items'] ?? null, $context->values(), TransformContext::forRun($context));
        if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            throw new WorkflowStepException('The loop\'s items are not a list.');
        }
        $count = count($items);
        $maxItems = $this->maxItemsFor($context);
        if ($count > $maxItems) {
            throw new WorkflowStepException("The loop has {$count} items; at most {$maxItems} may run.");
        }
        $workflowId = isset($config['workflowId']) ? (string) $config['workflowId'] : '';
        list($pin, $trigger, $workflow) = $this->calls->target($workflowId, $context);
        $this->calls->checkInputs($trigger, LoopOverConfig::INPUTS);
        $inFlight = LoopOverConfig::inFlight($config, $this->maxParallel);
        $loop = [
            'workflowId' => $workflowId,
            'versionId' => (string) $pin['id'],
            'version' => (int) $pin['number'],
            'count' => $count,
            'mode' => LoopOverConfig::mode($config),
            'maxParallel' => $inFlight,
        ];
        if ($count === 0) {
            return [NodeKindCatalog::SUB_PROCESS_DONE, [self::KEY => $loop, self::OUTPUTS => []]];
        }
        $call = $this->calls->run($workflowId, $workflow, $pin, $trigger, [], $context);
        $first = min($inFlight, $count);
        for ($index = 0; $index < $first; $index++) {
            $context->requestCall(self::child($call, $index, $items[$index]));
        }

        return [null, [self::KEY => $loop + ['items' => $items, 'next' => $first, 'results' => [], 'call' => $call]]];
    }

    /**
     * The child run of one item: the loop's call with the item and its index as inputs, and an event id of its own
     * (eventId), so each item is launched once.
     *
     * @param  array $call  The loop's call, as SubProcessCall::run builds it.
     * @param  int   $index
     * @param  mixed $item
     * @return array As RunLauncher::call takes it.
     */
    public static function child(array $call, int $index, $item)
    {
        $eventId = self::eventId((string) $call['inputs'][SubProcessCall::KEY]['stepId'], $index);
        $call['eventId'] = $eventId;
        $call['inputs']['eventId'] = $eventId;
        $call['inputs'][SubProcessCall::INPUTS] = ['item' => $item, 'index' => $index];
        $call['inputs'][SubProcessCall::KEY]['index'] = $index;

        return $call;
    }

    /**
     * The event id of an item's child run: a GUID-shaped hash of the step's id and the index, the same on every
     * attempt (workflow_runs.eventId holds 36 characters).
     *
     * @param  string $stepId
     * @param  int    $index
     * @return string
     */
    public static function eventId(string $stepId, int $index)
    {
        $hash = md5($stepId . ':' . $index);

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-'
            . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }
}
