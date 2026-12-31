<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The node kinds a workflow can use: the category each kind belongs to, the
 * config fields it takes and the output ports it offers. A port is where an
 * edge leaves the node: a switch has one per case plus `default`, a run of
 * an agent one per outcome.
 *
 * Config field types:
 * - `string`: a non-empty string;
 * - `cron`: a five-field cron expression (see CronExpression);
 * - `timezone`: an IANA timezone name, e.g. `Europe/Berlin`;
 * - `misfire`: a misfire policy, `fire_once`, `fire_all` or `skip` (see MisfirePolicy);
 * - `duration`: an ISO-8601 duration such as `PT15M` or `P2D`, above zero and
 *   not over the configured maximum (see TimerDuration);
 * - `ref:<Model>`: the id of a live row of that model (`User`, `Agent`), or
 *   an expression over the event such as `{issue.assigneeId}`;
 * - `conditions`: a non-empty list of `{field, operator, value}` objects;
 * - `cases`: a non-empty list of `{key, conditions}` objects with unique keys;
 * - `joinMode`: how many branches a join waits for, `all`, `any` or `n` (see JoinMode);
 * - `count`: a whole number from 1, the branches a join in mode `n` waits for;
 * - `workflow`: the id of a live workflow (a sub-process's target);
 * - `nameList`: a list of unique names (a called trigger's inputs, SubProcessConfig);
 * - `inputMap`, `outputMap`: an object of name => value or expression (SubProcessConfig);
 * - `boolean`: true or false;
 * - `loopItems`: an expression resolving to a list (a loop's items, LoopOverConfig);
 * - `loopMode`: how a loop runs its items, `sequential` or `parallel` (LoopOverConfig);
 * - `transformOutputs`: a non-empty object of name => `{"expr": <tree>}` (a transform step's outputs, TransformStep);
 * - `retry`: a step's own retry policy, `{maxAttempts, backoffBase, backoffMax}`, capped by the system maximum (see
 *   StepRetryPolicy); every node that can fail takes it.
 *
 * Flow nodes shape parallel branches (Process Platform — Workflow and BPM engine §3.2, §4.2): a parallel split is the
 * only node whose port may lead to several nodes (fanOut), one branch per target; a join waits for the branches of
 * that split as its mode says.
 *
 * A connector_action (Workflows D-015) also has a port per business outcome its operation declares (hasOutcomePorts):
 * the catalog does not know the operation, so it accepts any outcome name there and publish checks them against the
 * operation (ConnectorActionTargets).
 *
 * An action (other than end) or an actor may also have error ports (errorPorts, ErrorPorts): optional ports a failed
 * step takes instead of failing the run. An action other than end may have the optional `compensate` port
 * (compensatePorts, CompensationPaths): the path that undoes the action when the run fails later.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NodeKindCatalog
{
    public const TRIGGER = 'trigger';
    public const CONDITION = 'condition';
    public const ACTOR = 'actor';
    public const ACTION = 'action';
    public const TIMER = 'timer';
    public const FLOW = 'flow';

    /**
     * The kind that splits a path into parallel branches, and its port.
     */
    public const SPLIT = 'parallel_split';
    public const SPLIT_PORT = 'out';

    /**
     * The kind that joins parallel branches, and the port it continues by.
     */
    public const JOIN = 'join';
    public const JOIN_PORT = 'done';

    /**
     * The port a timer step takes once its time has come.
     */
    public const TIMER_PORT = 'done';

    /**
     * The port a switch takes when no case matches.
     */
    public const DEFAULT_PORT = 'default';

    /**
     * The kind that ends a path explicitly.
     */
    public const END = 'end';

    /**
     * The flow kind that calls another workflow as a sub-process and waits for its run (SubProcessCall), and the ports
     * it goes on by once that run ended: `done` when it completed, `failed` when it failed or was cancelled.
     */
    public const SUB_PROCESS = 'sub_process';
    public const SUB_PROCESS_DONE = 'done';
    public const SUB_PROCESS_FAILED = 'failed';

    /**
     * The flow kind that runs a called workflow once per item of a list, bounded (LoopOver, LoopProgress), and goes on
     * by `done` (outputs: the list of the child runs' outputs) or, when any child run failed, `failed`.
     */
    public const LOOP_OVER = 'loop_over';

    /**
     * The trigger kind of a workflow that is started only as another workflow's sub-process.
     */
    public const CALLED = 'called';

    /**
     * The trigger kind of an integration flow started by a connection's stored webhook delivery of one event type
     * (Workflows D-016): the dispatcher starts it from the inbox row (InboxRunStarter), never from an outbox event.
     */
    public const INBOUND_WEBHOOK = 'inbound_webhook';

    /**
     * Kinds by category but triggers: each kind lists its config fields
     * (name => [type, required]) and its fixed output ports. `cases` ports
     * come from config. Trigger kinds come from TriggerEventCatalog.
     *
     * @var array
     */
    private const KINDS = [
        self::CONDITION => [
            'filter' => ['effect' => SideEffectClass::PURE, 'config' => ['conditions' => ['conditions', true]], 'ports' => ['pass', 'fail']],
            'switch' => ['effect' => SideEffectClass::PURE, 'config' => ['cases' => ['cases', true]], 'ports' => [self::DEFAULT_PORT]],
        ],
        self::ACTOR => [
            RunAgentActor::KIND => [
                'effect' => SideEffectClass::AGENT,
                'config' => [
                    'agentId' => ['ref:Agent', true],
                    'prompt' => ['string', false],
                    'session' => ['string', false],
                    'model' => ['string', false],
                    'maxTurns' => ['string', false],
                    'claimTimeout' => ['string', false],
                    'timeout' => ['string', false],
                ],
                'ports' => RunAgentActor::OUTCOMES,
            ],
            AskUserActor::KIND => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => [
                    'userId' => ['ref:User', true],
                    'question' => ['string', true],
                    'deadline' => ['duration', false],
                ],
                'ports' => [AskUserActor::REPLIED, AskUserActor::REASSIGNED],
                'portsWhenSet' => ['deadline' => [AskUserActor::TIMEOUT]],
            ],
            UserTaskActor::KIND => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => [
                    'title' => ['string', true],
                    'assignee' => ['ref:User', true],
                    'fields' => ['formFields', true],
                    'deadline' => ['duration', false],
                    'escalation' => ['escalation', false],
                    'escalateTo' => ['ref:User', false],
                    'notifyUsers' => ['userList', false],
                ],
                'ports' => [UserTaskActor::DONE],
                'portsWhenEquals' => ['escalation' => [UserTaskEscalation::TIMEOUT => [UserTaskActor::TIMEOUT]]],
            ],
        ],
        self::ACTION => [
            'assign' => ['effect' => SideEffectClass::INTERNAL_WRITE, 'config' => ['assigneeId' => ['ref:User', true]], 'ports' => ['next']],
            'set_field' => ['effect' => SideEffectClass::INTERNAL_WRITE, 'config' => ['field' => ['string', true], 'value' => ['string', true]], 'ports' => ['next']],
            'set_status' => ['effect' => SideEffectClass::INTERNAL_WRITE, 'config' => ['status' => ['string', true]], 'ports' => ['next']],
            'add_comment' => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => ['body' => ['string', true], 'ownerId' => ['ref:User', false]],
                'ports' => ['next'],
            ],
            'create_issue' => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => [
                    'subject' => ['string', true],
                    'description' => ['string', false],
                    'typeId' => ['ref:Issuetype', false],
                    // Required in an integration flow, whose runs have no project (CreateIssueTargets, Workflows D-022).
                    'projectId' => ['ref:Project', false],
                    'priority' => ['string', false],
                    'status' => ['string', false],
                    'ownerId' => ['ref:User', false],
                    'assigneeId' => ['ref:User', false],
                ],
                'ports' => ['next'],
            ],
            'create_wiki' => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => ['title' => ['string', true], 'body' => ['string', false], 'ownerId' => ['ref:User', false]],
                'ports' => ['next'],
            ],
            'notify' => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => ['userId' => ['ref:User', true], 'message' => ['string', true]],
                'ports' => ['next'],
            ],
            'call_tool' => ['effect' => SideEffectClass::EXTERNAL_WRITE, 'config' => ['toolId' => ['string', true]], 'ports' => ['next']],
            // The kind's class is the bound of its operations' (external_read or external_write); the step records
            // its operation's own (ConnectorAction).
            ConnectorAction::KIND => [
                'effect' => SideEffectClass::EXTERNAL_WRITE,
                'config' => [
                    'connection' => ['string', true],
                    'operation' => ['string', true],
                    'inputs' => ['inputMap', false],
                    ConnectorAction::LINK_RECORD => ['boolean', false],
                ],
                'ports' => [ConnectorAction::DONE],
            ],
            // Computes named values into the run's vars (Workflows D-019).
            TransformStep::KIND => [
                'effect' => SideEffectClass::PURE,
                'config' => [TransformStep::FIELD => [TransformStep::TYPE, true]],
                'ports' => [TransformStep::PORT],
            ],
            self::END => ['effect' => SideEffectClass::PURE, 'config' => [], 'ports' => []],
        ],
        self::TIMER => [
            WorkflowTimer::DELAY => [
                'effect' => SideEffectClass::WAIT,
                'config' => ['duration' => ['duration', true]],
                'ports' => [self::TIMER_PORT],
            ],
            WorkflowTimer::WAIT_UNTIL => [
                'effect' => SideEffectClass::WAIT,
                'config' => ['until' => ['string', true]],
                'ports' => [self::TIMER_PORT],
            ],
        ],
        self::FLOW => [
            self::SPLIT => ['effect' => SideEffectClass::PURE, 'config' => [], 'ports' => [self::SPLIT_PORT]],
            self::JOIN => [
                'effect' => SideEffectClass::PURE,
                'config' => ['mode' => ['joinMode', true], 'count' => ['count', false]],
                'ports' => [self::JOIN_PORT],
            ],
            self::SUB_PROCESS => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => ['workflowId' => ['workflow', true], 'inputs' => ['inputMap', false]],
                'ports' => [self::SUB_PROCESS_DONE, self::SUB_PROCESS_FAILED],
            ],
            self::LOOP_OVER => [
                'effect' => SideEffectClass::INTERNAL_WRITE,
                'config' => [
                    'items' => ['loopItems', true],
                    'workflowId' => ['workflow', true],
                    'mode' => ['loopMode', false],
                    'maxParallel' => ['count', false],
                ],
                'ports' => [self::SUB_PROCESS_DONE, self::SUB_PROCESS_FAILED],
            ],
        ],
    ];

    /**
     * @return string[]
     */
    public function categories()
    {
        return array_keys(self::kinds());
    }

    /**
     * Whether the kind belongs to the category.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public function has($category, $kind)
    {
        return isset(self::kinds()[$category][$kind]);
    }

    /**
     * The port a flow node goes on by: a split by its port into every branch, a join (once its branches arrived)
     * by `done`.
     *
     * @param  string $kind
     * @return string
     */
    public static function flowPort($kind)
    {
        return $kind === self::SPLIT ? self::SPLIT_PORT : self::JOIN_PORT;
    }

    /**
     * Whether a port of a node of this kind may lead to several nodes: only a parallel split's may.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function fansOut($category, $kind)
    {
        return $category === self::FLOW && $kind === self::SPLIT;
    }

    /**
     * Whether a node of this kind joins parallel branches.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function joins($category, $kind)
    {
        return $category === self::FLOW && $kind === self::JOIN;
    }

    /**
     * Whether a node of this kind calls another workflow as a sub-process.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function callsSubProcess($category, $kind)
    {
        return $category === self::FLOW && $kind === self::SUB_PROCESS;
    }

    /**
     * Whether a node of this kind runs a called workflow once per item of a list.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function loopsOver($category, $kind)
    {
        return $category === self::FLOW && $kind === self::LOOP_OVER;
    }

    /**
     * Whether a node of this kind starts runs of another workflow: a sub-process or a loop over items. Its target is
     * pinned at the run's start (SubProcessPins) and checked at publish (SubProcessTargets).
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function callsWorkflow($category, $kind)
    {
        return self::callsSubProcess($category, $kind) || self::loopsOver($category, $kind);
    }

    /**
     * The side-effect class a kind declares (see SideEffectClass).
     *
     * @param  string $kind
     * @return string
     * @throws \InvalidArgumentException When no category has the kind.
     */
    public function sideEffectOf($kind)
    {
        foreach (self::kinds() as $kinds) {
            if (isset($kinds[$kind])) {
                if (!isset($kinds[$kind]['effect'])) {
                    throw new \InvalidArgumentException("Workflow node kind {$kind} declares no side-effect class.");
                }
                return $kinds[$kind]['effect'];
            }
        }
        throw new \InvalidArgumentException("Unknown workflow node kind {$kind}.");
    }

    /**
     * The lane a step of the kind runs on: internal, external or agent.
     *
     * @param  string $kind
     * @return string
     */
    public function laneOf($kind)
    {
        return SideEffectClass::lane($this->sideEffectOf($kind));
    }

    /**
     * The kind's config fields: name => ['type' => string, 'required' => bool].
     *
     * @param  string $category
     * @param  string $kind
     * @return array
     */
    public function configFields($category, $kind)
    {
        $fields = [];
        foreach ($this->spec($category, $kind)['config'] as $name => list($type, $required)) {
            $fields[$name] = ['type' => $type, 'required' => $required];
        }
        if (ErrorPorts::canFail($category, $kind)) {
            $fields[StepRetryPolicy::FIELD] = ['type' => StepRetryPolicy::FIELD, 'required' => false];
        }

        return $fields;
    }

    /**
     * The output ports of a node of this kind with this config.
     *
     * @param  string $category
     * @param  string $kind
     * @param  array  $config
     * @return string[]
     */
    public function ports($category, $kind, array $config)
    {
        $ports = [];
        foreach ($this->configFields($category, $kind) as $name => $field) {
            if ($field['type'] === 'cases' && isset($config[$name]) && is_array($config[$name])) {
                foreach ($config[$name] as $case) {
                    if (is_array($case) && isset($case['key']) && is_string($case['key'])) {
                        $ports[] = $case['key'];
                    }
                }
            }
        }

        $spec = $this->spec($category, $kind);
        $ports = array_merge($ports, $spec['ports']);
        foreach ($spec['portsWhenSet'] ?? [] as $field => $extra) {
            if (isset($config[$field]) && $config[$field] !== '') {
                $ports = array_merge($ports, $extra);
            }
        }

        foreach ($spec['portsWhenEquals'] ?? [] as $field => $byValue) {
            if (isset($config[$field]) && is_string($config[$field]) && isset($byValue[$config[$field]])) {
                $ports = array_merge($ports, $byValue[$config[$field]]);
            }
        }

        return array_values(array_unique($ports));
    }

    /**
     * The optional error ports of a node of this kind (ErrorPorts): `error` and `error:<class>` for a node that can
     * fail, none for any other. They are never required to be connected.
     *
     * @param  string $category
     * @param  string $kind
     * @return string[]
     */
    public function errorPorts($category, $kind)
    {
        return $this->has($category, $kind) && ErrorPorts::canFail($category, $kind) ? ErrorPorts::all() : [];
    }

    /**
     * Whether only an integration flow may have a node of this kind (Workflows D-005): a connector_action (D-015) or an
     * inbound_webhook trigger (D-016).
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function integrationOnly($category, $kind)
    {
        return self::hasOutcomePorts($category, $kind) || ($category === self::TRIGGER && $kind === self::INBOUND_WEBHOOK);
    }

    /**
     * Whether a node of this kind also has a port per business outcome of its operation (Workflows D-015): any name an
     * outcome may have (OperationDescriptor::NAME_PATTERN) is accepted on an edge; publish checks it is one the
     * operation declares, and that each declared one is connected (ConnectorActionTargets).
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function hasOutcomePorts($category, $kind)
    {
        return $category === self::ACTION && $kind === ConnectorAction::KIND;
    }

    /**
     * The optional compensate port of a node of this kind (CompensationPaths): `compensate` for an action other than
     * end, none for any other. It is never required to be connected.
     *
     * @param  string $category
     * @param  string $kind
     * @return string[]
     */
    public function compensatePorts($category, $kind)
    {
        return $this->has($category, $kind) && CompensationPaths::canCompensate($category, $kind)
            ? [CompensationPaths::PORT] : [];
    }

    /**
     * The users and agents a node of this kind with this config names, as
     * ['entityType' => <Model>, 'entityId' => <id>] pairs. Expressions name
     * no one until the workflow runs, so they are left out.
     *
     * @param  string $category
     * @param  string $kind
     * @param  array  $config
     * @return array
     */
    public function references($category, $kind, array $config)
    {
        $references = [];
        foreach ($this->configFields($category, $kind) as $name => $field) {
            $entityType = self::refModel($field['type']);
            if ($entityType === null || !isset($config[$name]) || !is_string($config[$name])) {
                continue;
            }
            $value = trim($config[$name]);
            if ($value !== '' && !self::isExpression($value)) {
                $references[] = ['entityType' => $entityType, 'entityId' => $value];
            }
        }

        return $references;
    }

    /**
     * The model a `ref:<Model>` type points at, or null for other types.
     *
     * @param  string $type
     * @return string|null
     */
    public static function refModel($type)
    {
        return strpos($type, 'ref:') === 0 ? substr($type, 4) : null;
    }

    /**
     * Whether a value is an expression: a brace expression over the event, e.g. `{issue.assigneeId}`, or a transform
     * expression tree `{"expr": <tree>}` (Workflows D-018).
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isExpression($value)
    {
        if (self::isTree($value)) {
            return true;
        }

        return is_string($value) && (bool) preg_match('/^\{[^{}]+\}$/', trim($value));
    }

    /**
     * Whether a value is a transform expression tree: an object holding only `expr`. Any other object is a literal.
     *
     * @param  mixed $value
     * @return bool
     */
    public static function isTree($value)
    {
        return is_array($value) && array_keys($value) === ['expr'];
    }

    /**
     * @param  string $category
     * @param  string $kind
     * @return array
     */
    private function spec($category, $kind)
    {
        if (!$this->has($category, $kind)) {
            throw new \InvalidArgumentException("Unknown workflow node kind {$category}/{$kind}.");
        }

        return self::kinds()[$category][$kind];
    }

    /**
     * Every kind by category: the trigger events and the schedule first.
     *
     * @return array
     */
    private static function kinds()
    {
        static $kinds = null;
        if ($kinds === null) {
            $triggers = [];
            foreach ((new TriggerEventCatalog())->names() as $name) {
                $triggers[$name] = ['effect' => SideEffectClass::PURE, 'config' => [], 'ports' => ['next']];
            }
            $triggers[TriggerEventCatalog::SCHEDULE] = [
                'effect' => SideEffectClass::PURE,
                'config' => [
                    'cron' => ['cron', true],
                    'timezone' => ['timezone', false],
                    'misfirePolicy' => ['misfire', false],
                ],
                'ports' => ['next'],
            ];
            // A called workflow declares the inputs its callers pass and the outputs it hands back (SubProcessCall).
            $triggers[self::CALLED] = [
                'effect' => SideEffectClass::PURE,
                'config' => ['inputs' => ['nameList', false], 'outputs' => ['outputMap', false]],
                'ports' => ['next'],
            ];
            // A connection by name in the workflow's workspace and an event type its connector declares; publish
            // checks both (InboundWebhookTargets).
            $triggers[self::INBOUND_WEBHOOK] = [
                'effect' => SideEffectClass::PURE,
                'config' => ['connection' => ['string', true], 'eventType' => ['string', true]],
                'ports' => ['next'],
            ];
            $kinds = [self::TRIGGER => $triggers] + self::KINDS;
        }

        return $kinds;
    }
}
