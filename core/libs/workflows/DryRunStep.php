<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Takes one node of a dry run (WorkflowDryRun) by the side-effect class its kind declares, so nothing is written:
 *
 * - pure: a trigger, condition, split, join or end runs as in a real run;
 * - internal_write: an action reports its change (WorkflowAction::preview) instead of making it; a human actor step
 *   (ask a user, user task) records the wait; a sub-process or loop over items dry-runs the workflow it calls
 *   (DryRunCalls);
 * - agent: a 'Run agent' step records the request it would send;
 * - external_read, external_write: a connector step records the request its operation would send, masked, and goes on
 *   without calling the connection (DryRunConnectorStep);
 * - wait: a timer records when it would go on.
 *
 * A step that waits (an actor or a timer) goes on at once by the outcome the caller chose for its node, with the
 * outputs the caller gave as the actor's answer, or else by its first port.
 *
 * Any other node is refused (DryRunRefusal): a class or a kind this class does not know (the other external steps,
 * or a kind added later) is never carried out, so it cannot write by accident.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunStep
{
    /**
     * The effect of an internal write: the change it would make.
     */
    public const PREVIEW = 'preview';

    /**
     * The effect of a 'Run agent' step: the request it would send.
     */
    public const AGENT_REQUEST = 'agent_request';

    /**
     * The effect of an actor or timer step: the wait it would start.
     */
    public const WAIT = 'wait';

    /**
     * @var NodeKindCatalog
     */
    private $kinds;

    /**
     * @var ActionCatalog
     */
    private $actions;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var ConditionEvaluator
     */
    private $conditions;

    /**
     * @var WorkflowTimer
     */
    private $timers;

    /**
     * @var DryRunCalls
     */
    private $calls;

    /**
     * @var TransformStep
     */
    private $transforms;

    /**
     * @var DryRunConnectorStep
     */
    private $connectors;

    /**
     * @param NodeKindCatalog    $kinds
     * @param ActionCatalog      $actions     Previews the internal writes.
     * @param ExpressionResolver $expressions
     * @param ConditionEvaluator $conditions
     * @param WorkflowTimer      $timers      Works out when a timer would go on.
     * @param DryRunCalls        $calls       Dry-runs sub-processes and loops.
     * @param TransformStep|null $transforms  Runs transform steps (they are pure).
     * @param DryRunConnectorStep|null $connectors Records connector steps' requests.
     */
    public function __construct(
        NodeKindCatalog $kinds,
        ActionCatalog $actions,
        ExpressionResolver $expressions,
        ConditionEvaluator $conditions,
        WorkflowTimer $timers,
        DryRunCalls $calls,
        ?TransformStep $transforms = null,
        ?DryRunConnectorStep $connectors = null
    ) {
        $this->kinds = $kinds;
        $this->actions = $actions;
        $this->expressions = $expressions;
        $this->conditions = $conditions;
        $this->timers = $timers;
        $this->calls = $calls;
        $this->transforms = $transforms ?: new TransformStep();
        $this->connectors = $connectors ?: new DryRunConnectorStep(new ConnectorOperations(), $expressions);
    }

    /**
     * The side-effect class of the node's kind.
     *
     * @param  array $node
     * @return string
     * @throws DryRunRefusal When the kind is not one the catalog knows in the node's category.
     */
    public function effectClass(array $node)
    {
        if (!$this->kinds->has($node['category'], $node['kind'])) {
            throw new DryRunRefusal("A dry run cannot take a {$node['category']} step {$node['kind']}.", 422);
        }
        try {
            return $this->kinds->sideEffectOf($node['kind']);
        } catch (\InvalidArgumentException $e) {
            throw new DryRunRefusal($e->getMessage(), 422);
        }
    }

    /**
     * Takes the node without side effects.
     *
     * @param  array      $node
     * @param  RunContext $context  The run at the step; its step id is set.
     * @param  array      $outcomes Node id => the port its step goes on by, or {port, outputs}.
     * @param  callable   $child    Dry-runs a called workflow (see DryRunCalls).
     * @return array {port: ?string, outputs: array, effect: ?array, answered: bool (whether the next steps read the
     *               outputs as `step`)}
     * @throws DryRunRefusal When the node cannot be taken without side effects.
     * @throws \Throwable    When the step fails.
     */
    public function take(array $node, RunContext $context, array $outcomes, callable $child)
    {
        $class = $this->effectClass($node);
        switch ($class) {
            case SideEffectClass::PURE:
                if (TransformStep::is($node['category'], $node['kind'])) {
                    // It sets the dry run's vars on the context, as a run's step does (Workflows D-019).
                    return self::result(TransformStep::PORT, $this->transforms->run($node['config'], $context));
                }
                return self::result($this->pure($node, $context));
            case SideEffectClass::INTERNAL_WRITE:
                return $this->internalWrite($node, $context, $outcomes, $child);
            case SideEffectClass::EXTERNAL_READ:
            case SideEffectClass::EXTERNAL_WRITE:
                if (ConnectorAction::waits($node['category'], $node['kind'])) {
                    $taken = $this->connectors->take($node, $context, $outcomes);

                    return self::result($taken['port'], $taken['outputs'], $taken['effect'], true);
                }
                break;
            case SideEffectClass::AGENT:
                if ($node['category'] === NodeKindCatalog::ACTOR) {
                    return $this->answered($node, $context, $outcomes, self::AGENT_REQUEST);
                }
                break;
            case SideEffectClass::WAIT:
                if ($node['category'] === NodeKindCatalog::TIMER) {
                    return $this->timer($node, $context);
                }
                break;
        }

        throw new DryRunRefusal("A dry run cannot take a {$class} step ({$node['kind']}).", 422);
    }

    /**
     * The node's settings with their expressions resolved, as far as they resolve: what the trace shows.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return array
     */
    public function inputs(array $config, RunContext $context)
    {
        $inputs = [];
        foreach ($config as $name => $setting) {
            try {
                $inputs[$name] = $this->expressions->resolve($setting, $context->values(), TransformContext::forRun($context));
            } catch (\Throwable $e) {
                $inputs[$name] = $setting;
            }
        }

        return $inputs;
    }

    /**
     * @param  array      $node
     * @param  RunContext $context
     * @return string|null The port.
     * @throws DryRunRefusal When the pure kind is not one a dry run knows.
     */
    private function pure(array $node, RunContext $context)
    {
        switch ($node['category']) {
            case NodeKindCatalog::TRIGGER:
                return 'next';
            case NodeKindCatalog::CONDITION:
                if ($node['kind'] === 'switch') {
                    return $this->conditions->switchPort(
                        $node['config'],
                        $context->values(),
                        TransformContext::forRun($context)
                    );
                }
                if ($node['kind'] === 'filter') {
                    return $this->conditions->filter(
                        $node['config'],
                        $context->values(),
                        TransformContext::forRun($context)
                    );
                }
                break;
            case NodeKindCatalog::FLOW:
                if ($node['kind'] === NodeKindCatalog::SPLIT || $node['kind'] === NodeKindCatalog::JOIN) {
                    return NodeKindCatalog::flowPort($node['kind']);
                }
                break;
            case NodeKindCatalog::ACTION:
                if ($node['kind'] === NodeKindCatalog::END) {
                    return null;
                }
                break;
        }

        throw new DryRunRefusal("A dry run cannot take a {$node['category']} step {$node['kind']}.", 422);
    }

    /**
     * @param  array      $node
     * @param  RunContext $context
     * @param  array      $outcomes
     * @param  callable   $child
     * @return array As take returns it.
     * @throws DryRunRefusal When the kind has no dry run.
     */
    private function internalWrite(array $node, RunContext $context, array $outcomes, callable $child)
    {
        if ($node['category'] === NodeKindCatalog::ACTION) {
            $change = $this->actions->action($node['kind'])->preview($node['config'], $context);
            $outputs = ['entityType' => $change['model'], 'entityId' => $change['id']];

            return self::result('next', $outputs, ['type' => self::PREVIEW, 'change' => $change]);
        }
        if ($node['category'] === NodeKindCatalog::ACTOR) {
            return $this->answered($node, $context, $outcomes, self::WAIT);
        }
        if (NodeKindCatalog::callsSubProcess($node['category'], $node['kind'])) {
            list($port, $outputs, $effect) = $this->calls->subProcess($node['config'], $context, $child);

            return self::result($port, $outputs, $effect, true);
        }
        if (NodeKindCatalog::loopsOver($node['category'], $node['kind'])) {
            list($port, $outputs, $effect) = $this->calls->loop($node['config'], $context, $child);

            return self::result($port, $outputs, $effect, true);
        }

        throw new DryRunRefusal("A dry run cannot take a {$node['category']} step {$node['kind']}.", 422);
    }

    /**
     * An actor step: records what it would ask for and goes on by the chosen outcome.
     *
     * @param  array      $node
     * @param  RunContext $context
     * @param  array      $outcomes
     * @param  string     $type     AGENT_REQUEST or WAIT.
     * @return array As take returns it.
     * @throws DryRunRefusal         When the chosen outcome is not one of the node's ports.
     * @throws WorkflowStepException When a setting does not resolve, as in a real run.
     */
    private function answered(array $node, RunContext $context, array $outcomes, $type)
    {
        $request = [];
        foreach ($node['config'] as $name => $setting) {
            $request[$name] = $this->expressions->resolve($setting, $context->values(), TransformContext::forRun($context));
        }
        list($port, $outputs) = $this->outcome($node, $outcomes);

        return self::result(
            $port,
            $outputs,
            ['type' => $type, 'kind' => $node['kind'], 'request' => $request, 'outcome' => $port],
            true
        );
    }

    /**
     * A timer step: records when it would go on, and goes on by `done`.
     *
     * @param  array      $node
     * @param  RunContext $context
     * @return array As take returns it.
     * @throws WorkflowStepException When the timer's settings are not valid, as in a real run.
     */
    private function timer(array $node, RunContext $context)
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $dueAt = $this->timers->dueAt($node['kind'], $node['config'], $context->values(), $now)->format('Y-m-d H:i:s');

        return self::result(
            NodeKindCatalog::TIMER_PORT,
            ['dueAt' => $dueAt],
            ['type' => self::WAIT, 'kind' => $node['kind'], 'until' => $dueAt, 'outcome' => NodeKindCatalog::TIMER_PORT]
        );
    }

    /**
     * The port and answer a waiting step goes on with: the caller's choice for the node, else its first port.
     *
     * @param  array $node
     * @param  array $outcomes
     * @return array [port, outputs]
     * @throws DryRunRefusal When the chosen port is not one of the node's.
     */
    private function outcome(array $node, array $outcomes)
    {
        $ports = $this->kinds->ports($node['category'], $node['kind'], $node['config']);
        $chosen = $outcomes[$node['id']] ?? null;
        $outputs = [];
        if (is_array($chosen)) {
            $outputs = isset($chosen['outputs']) && is_array($chosen['outputs']) ? $chosen['outputs'] : [];
            $chosen = $chosen['port'] ?? null;
        }
        if ($chosen === null || $chosen === '') {
            return [$ports ? $ports[0] : null, $outputs];
        }
        if (!is_string($chosen) || !in_array($chosen, $ports, true)) {
            throw new DryRunRefusal(
                "Step {$node['id']} has no outcome " . var_export($chosen, true) . '.',
                422
            );
        }

        return [$chosen, $outputs];
    }

    /**
     * @param  string|null $port
     * @param  array       $outputs
     * @param  array|null  $effect
     * @param  bool        $answered
     * @return array
     */
    private static function result($port, array $outputs = [], $effect = null, $answered = false)
    {
        return ['port' => $port, 'outputs' => $outputs, 'effect' => $effect, 'answered' => $answered];
    }
}
