<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\RuntimeConfig;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Executes a workflow's draft, or one of its published versions, against a sample payload, in memory and without side
 * effects (Process Platform — Workflow and BPM engine §6, PP-018). Nothing is written: no run, step, token, job,
 * outbox row or record. Each node is taken by its side-effect class (DryRunStep): pure steps run, internal writes
 * report the change they would make, agent steps record their request, waits record the wait and go on by the outcome
 * the caller chose for the node, sub-processes and loops dry-run the version they call (DryRunCalls). A node of any
 * other class or kind is refused, and the dry run fails.
 *
 * The run moves on tokens, as the durable runtime does (WorkflowStepJob): a parallel split opens one token per branch,
 * a join goes on by `done` once its mode is satisfied (JoinMode) and absorbs the tokens arriving later, and the tokens
 * take their steps one after the other in the order they were opened. A failed step goes on by its error port when it
 * has one (`error:<class>`, then `error`; ErrorPorts), and the next steps read the failure as `error`; otherwise it
 * fails the run. A step after an answered wait reads the answer as `step`. Transform steps set the dry run's vars,
 * which the later steps read as `vars` and the result shows (Workflows D-019). Compensation paths are not dry-run.
 *
 * The run is bounded by the step budget (CascadeLimits::maxRunSteps) over all its steps, called workflows' included.
 *
 * The result is the trace of each step (node, token, inputs, outputs, effect, error, duration, cost), the path taken, the
 * egress and total cost (DryRunReport) and, for the graph run, its validation errors (WorkflowGraph::errors), which do
 * not stop the dry run.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRun
{
    /**
     * @var WorkflowGraphReader
     */
    private $drafts;

    /**
     * @var WorkflowVersionGraph
     */
    private $versions;

    /**
     * @var DryRunStep
     */
    private $step;

    /**
     * @var SubProcessPins
     */
    private $pins;

    /**
     * @var WorkflowGraph
     */
    private $validator;

    /**
     * @var int
     */
    private $maxSteps;

    /**
     * @var int The steps the current dry run may still take.
     */
    private $stepsLeft = 0;

    /**
     * @param WorkflowGraphReader|null  $drafts    Reads workflows and their drafts.
     * @param WorkflowVersionGraph|null $versions  Reads published versions.
     * @param DryRunStep|null           $step      Takes each node.
     * @param RuntimeConfig|null        $config    The loop and timer limits; the settings' when null.
     * @param int|null                  $maxSteps  CascadeLimits::maxRunSteps when null.
     */
    public function __construct(
        ?WorkflowGraphReader $drafts = null,
        ?WorkflowVersionGraph $versions = null,
        ?DryRunStep $step = null,
        ?RuntimeConfig $config = null,
        ?int $maxSteps = null
    ) {
        $this->drafts = $drafts ?: new WorkflowGraphReader();
        $this->versions = $versions ?: new WorkflowVersionGraph();
        $this->pins = new SubProcessPins($this->drafts, $this->versions);
        $this->validator = new WorkflowGraph();
        $this->maxSteps = $maxSteps ?? CascadeLimits::maxRunSteps();
        $this->step = $step ?: $this->defaultStep($config ?: RuntimeConfig::fromSettings());
    }

    /**
     * Dry-runs the workflow's draft, or one of its versions, from a trigger for a payload.
     *
     * @param  string      $workflowId
     * @param  string|null $versionId     The version to run; the draft when null.
     * @param  array       $payload       The trigger payload the sample stands for (DryRunSample).
     * @param  string|null $triggerNodeId The trigger to start from; the graph's only one when null.
     * @param  array       $outcomes      Node id => the port a waiting step goes on by, or {port, outputs}: the
     *                                    outputs are the actor's answer the next steps read as `step`.
     * @return array runId, workflowId, versionId, triggerNodeId, status, error, refused (whether a node was refused),
     *               path, steps, answer (what the last waiting step answered), vars (the run's vars
     *               at its end, D-019), egress and cost (DryRunReport), validationErrors
     * @throws DryRunRefusal When the workflow, version or trigger does not exist, or the workflow would not run for
     *                       the payload's project.
     */
    public function run($workflowId, $versionId, array $payload, $triggerNodeId = null, array $outcomes = [])
    {
        $workflow = $this->drafts->workflow((string) $workflowId);
        if ($workflow === null) {
            throw new DryRunRefusal("Workflow {$workflowId} does not exist.", 404);
        }
        $draft = $versionId === null || $versionId === '';
        $source = $draft ? $this->drafts : $this->versions;
        $graphId = $draft ? (string) $workflow['id'] : (string) $versionId;
        $nodes = $source->nodes($graphId);
        $edges = $source->edges($graphId);
        if (!$draft && $nodes === []) {
            throw new DryRunRefusal("Version {$versionId} of workflow {$workflowId} does not exist.", 404);
        }
        $projectId = isset($payload['projectId']) ? $payload['projectId'] : null;
        if (!WorkflowScope::covers(isset($workflow['scope']) ? $workflow['scope'] : [], $projectId)) {
            throw new DryRunRefusal(
                $projectId === null || $projectId === ''
                    ? 'The event has no project, so the workflow would not run for it.'
                    : "The workflow's scope does not include project {$projectId}, so it would not run for it.",
                422
            );
        }
        $trigger = self::trigger($nodes, $triggerNodeId);
        $pins = $draft ? $this->pins->forNodes($nodes) : $this->pins->of($graphId);

        $this->stepsLeft = $this->maxSteps;
        $result = $this->walk($workflow, $draft ? null : $graphId, $nodes, $edges, $trigger, $payload, $outcomes, $pins);
        $result['validationErrors'] = $this->validator->errors($nodes, $edges);

        return $result;
    }

    /**
     * The trigger to start from: the one named, or the graph's only one.
     *
     * @param  array[]     $nodes
     * @param  string|null $nodeId
     * @return string
     * @throws DryRunRefusal
     */
    public static function trigger(array $nodes, $nodeId)
    {
        $triggers = [];
        foreach ($nodes as $node) {
            if ($node['category'] === NodeKindCatalog::TRIGGER) {
                $triggers[] = (string) $node['id'];
            }
        }
        if ($nodeId !== null && $nodeId !== '') {
            if (!in_array((string) $nodeId, $triggers, true)) {
                throw new DryRunRefusal("The workflow has no trigger {$nodeId}.", 404);
            }

            return (string) $nodeId;
        }
        if (count($triggers) !== 1) {
            throw new DryRunRefusal(
                $triggers === [] ? 'The workflow has no trigger.' : 'The workflow has several triggers: name one.',
                422
            );
        }

        return $triggers[0];
    }

    /**
     * Runs a graph's tokens from the trigger until none is left, a step fails the run or the budget is spent.
     *
     * @param  array       $workflow  As WorkflowGraphReader::workflow reads it.
     * @param  string|null $versionId Null for the draft.
     * @param  array[]     $nodes
     * @param  array[]     $edges
     * @param  string      $triggerNodeId
     * @param  array       $payload
     * @param  array       $outcomes
     * @param  array       $pins      The versions the graph's sub-processes call (SubProcessPins).
     * @return array As run returns it, without validationErrors.
     */
    private function walk(
        array $workflow,
        $versionId,
        array $nodes,
        array $edges,
        $triggerNodeId,
        array $payload,
        array $outcomes,
        array $pins
    ) {
        $byId = [];
        foreach ($nodes as $node) {
            $byId[(string) $node['id']] = $node;
        }
        $next = [];
        $incoming = [];
        foreach ($edges as $edge) {
            $next[$edge['fromNodeId']][$edge['fromPort']][] = $edge['toNodeId'];
            $incoming[$edge['toNodeId']] = ($incoming[$edge['toNodeId']] ?? 0) + 1;
        }
        $runId = create_guid();
        $meta = [
            'id' => $workflow['id'],
            'name' => $workflow['name'],
            'version' => $workflow['version'],
            'kind' => $workflow['kind'] ?? null,
            'workspaceId' => $workflow['workspaceId'] ?? null,
        ];
        $actingUserId = $workflow['ownerId'] ?: $workflow['createdUser'];
        $child = function ($workflowId, $calledVersionId, array $calledPayload) use ($outcomes) {
            return $this->called($workflowId, $calledVersionId, $calledPayload, $outcomes);
        };

        $tokens = [['id' => create_guid(), 'nodeId' => (string) $triggerNodeId, 'payload' => $payload]];
        $steps = [];
        $status = RunStatus::COMPLETED;
        $error = null;
        $refused = false;
        $answer = null;
        $arrived = [];
        $joined = [];
        // The run's vars (Workflows D-019): run-wide, as the durable runtime keeps them on the run.
        $vars = [];
        while ($tokens !== []) {
            $token = array_shift($tokens);
            if ($this->stepsLeft <= 0) {
                list($status, $error) = [RunStatus::FAILED, 'The dry run took more than ' . $this->maxSteps . ' steps.'];
                break;
            }
            $this->stepsLeft--;
            if (!isset($byId[$token['nodeId']])) {
                list($status, $error) = [RunStatus::FAILED, "Node {$token['nodeId']} is not in the workflow."];
                break;
            }
            $node = $byId[$token['nodeId']];
            $started = microtime(true);
            $context = new RunContext($runId, $meta, $actingUserId, $token['payload']);
            $context->pins = $pins;
            $context->versionId = $versionId === null || $versionId === '' ? null : (string) $versionId;
            $context->step = ['id' => create_guid(), 'nodeId' => (string) $node['id']];
            $context->vars = $vars;
            $step = [
                'sequence' => count($steps) + 1,
                'nodeId' => (string) $node['id'],
                'tokenId' => $token['id'],
                'category' => $node['category'],
                'kind' => $node['kind'],
                'effectClass' => null,
                'status' => RunStatus::COMPLETED,
                'port' => null,
                'inputs' => $this->step->inputs($node['config'], $context),
                'outputs' => [],
                'effect' => null,
                'error' => null,
                'durationMs' => 0,
                'cost' => DryRunReport::none(),
            ];

            if ($node['category'] === NodeKindCatalog::FLOW && $node['kind'] === NodeKindCatalog::JOIN) {
                $joinId = (string) $node['id'];
                $arrived[$joinId] = ($arrived[$joinId] ?? 0) + 1;
                $needed = JoinMode::needed($node['config'], $incoming[$joinId] ?? 0);
                if (isset($joined[$joinId]) || $arrived[$joinId] < $needed) {
                    $step['status'] = RunJoin::ARRIVED;
                    $step['outputs'] = isset($joined[$joinId])
                        ? ['absorbed' => true] : ['arrived' => $arrived[$joinId], 'needed' => $needed];
                    $steps[] = $step;
                    continue;
                }
                $joined[$joinId] = true;
            }

            try {
                $step['effectClass'] = $this->step->effectClass($node);
                $taken = $this->step->take($node, $context, $outcomes, $child);
                $step['port'] = $taken['port'];
                $step['outputs'] = $taken['outputs'];
                $step['effect'] = $taken['effect'];
                $vars = $context->vars;
                if ($taken['answered']) {
                    $token['payload']['step'] = $answer = $taken['outputs'];
                }
            } catch (DryRunRefusal $refusal) {
                $step['status'] = RunStatus::FAILED;
                $step['error'] = $refusal->getMessage();
                $step['durationMs'] = self::since($started);
                $step['cost'] = DryRunReport::cost($step['effect'], $step['durationMs']);
                $steps[] = $step;
                list($status, $error, $refused) = [RunStatus::FAILED, $refusal->getMessage(), true];
                break;
            } catch (\Throwable $e) {
                $failure = self::failure($e);
                if ($failure['message'] === WorkflowStep::UNEXPECTED_MESSAGE) {
                    self::log("Dry run of workflow {$workflow['id']} step {$node['id']} failed: {$e->getMessage()}");
                }
                $step['status'] = RunStatus::FAILED;
                $step['error'] = $failure['message'];
                $step['outputs'] = $failure;
                $step['port'] = self::errorPort($node, $next, $failure['class']);
                if ($step['port'] === null) {
                    $step['durationMs'] = self::since($started);
                    $step['cost'] = DryRunReport::cost($step['effect'], $step['durationMs']);
                    $steps[] = $step;
                    list($status, $error) = [RunStatus::FAILED, $failure['message']];
                    break;
                }
                $token['payload']['error'] = $failure;
            }
            $step['durationMs'] = self::since($started);
            $step['cost'] = DryRunReport::cost($step['effect'], $step['durationMs']);
            $steps[] = $step;

            $targets = $step['port'] === null ? [] : ($next[$node['id']][$step['port']] ?? []);
            if (count($targets) > 1 && $node['kind'] !== NodeKindCatalog::SPLIT) {
                list($status, $error) = [
                    RunStatus::FAILED,
                    "Only a parallel split follows several paths; node {$node['id']} has {$step['port']} edges to "
                    . count($targets) . ' nodes.',
                ];
                break;
            }
            foreach ($targets as $target) {
                $tokens[] = [
                    'id' => count($targets) > 1 ? create_guid() : $token['id'],
                    'nodeId' => (string) $target,
                    'payload' => $token['payload'],
                ];
            }
        }

        return [
            'runId' => $runId,
            'workflowId' => (string) $workflow['id'],
            'versionId' => $versionId,
            'triggerNodeId' => (string) $triggerNodeId,
            'status' => $status,
            'error' => $error,
            'refused' => $refused,
            'path' => array_values(array_unique(array_column(array_filter($steps, function ($step) {
                return $step['status'] !== RunJoin::ARRIVED;
            }), 'nodeId'))),
            'steps' => $steps,
            'answer' => $answer,
            'vars' => $vars,
            'egress' => DryRunReport::egress($steps),
            'cost' => DryRunReport::total($steps),
        ];
    }

    /**
     * Dry-runs the version a sub-process or loop step calls, from its called trigger.
     *
     * @param  string $workflowId
     * @param  string $versionId
     * @param  array  $payload
     * @param  array  $outcomes
     * @return array As walk returns it.
     * @throws DryRunRefusal When a node of the called workflow is refused: the whole dry run is.
     */
    private function called($workflowId, $versionId, array $payload, array $outcomes)
    {
        if ($this->stepsLeft <= 0) {
            // Spent: don't read another graph (a loop would do it once per remaining item).
            throw new WorkflowStepException('The dry run took more than ' . $this->maxSteps . ' steps.');
        }
        $workflow = $this->drafts->workflow((string) $workflowId);
        $nodes = $this->versions->nodes((string) $versionId);
        $trigger = SubProcessConfig::calledTrigger($nodes);
        if ($workflow === null || $trigger === null) {
            throw new WorkflowStepException('The called workflow does not start with a called trigger.');
        }
        $run = $this->walk(
            $workflow,
            (string) $versionId,
            $nodes,
            $this->versions->edges((string) $versionId),
            (string) $trigger['id'],
            $payload,
            $outcomes,
            $this->pins->of((string) $versionId)
        );
        if ($run['refused']) {
            // A node of the called workflow was refused, not failed: so is the caller's step.
            throw new DryRunRefusal("Called workflow {$workflowId}: {$run['error']}", 422);
        }

        return $run;
    }

    /**
     * The error port a failed step goes on by: `error:<class>`, else `error`, when the node has an edge from it.
     *
     * @param  array  $node
     * @param  array  $next
     * @param  string $class
     * @return string|null
     */
    private static function errorPort(array $node, array $next, $class)
    {
        if (!ErrorPorts::canFail($node['category'], $node['kind'])) {
            return null;
        }
        foreach (ErrorPorts::forClass($class) as $port) {
            if (!empty($next[$node['id']][$port])) {
                return $port;
            }
        }

        return null;
    }

    /**
     * A failed step's class and message, as WorkflowStep records them: a message not written for users is hidden.
     *
     * @param  \Throwable $error
     * @return array class, message
     */
    private static function failure(\Throwable $error)
    {
        $written = $error instanceof WorkflowStepException || $error instanceof JobError;

        return [
            'class' => ErrorPorts::classOf($error),
            'message' => $written ? $error->getMessage() : WorkflowStep::UNEXPECTED_MESSAGE,
        ];
    }

    /**
     * Logs an error the trace hides from the user, as WorkflowStep does.
     *
     * @param  string $message
     * @return void
     */
    private static function log($message)
    {
        global $logger;

        if ($logger) {
            $logger->error($message);
        }
    }

    /**
     * @param  float $started
     * @return int Milliseconds since then.
     */
    private static function since($started)
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    /**
     * The step taker with Gaia's actions, timers and limits.
     *
     * @param  RuntimeConfig $config
     * @return DryRunStep
     */
    private function defaultStep(RuntimeConfig $config)
    {
        $users = new UserSelector();
        $expressions = new ExpressionResolver($users->functions());

        return new DryRunStep(
            new NodeKindCatalog(),
            new ActionCatalog(new WorkflowRecords(), $users, $expressions),
            $expressions,
            new ConditionEvaluator($expressions),
            new WorkflowTimer($expressions, $config->timerMaxDays()),
            new DryRunCalls(
                new SubProcessCall($this->drafts, $this->versions, $expressions),
                $expressions,
                $config->loopMaxItems(),
                CascadeLimits::maxDepth()
            )
        );
    }
}
