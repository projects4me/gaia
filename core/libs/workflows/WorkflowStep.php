<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitResolver;

use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\JobTimeBudgetExceeded;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\WorkerStopping;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Carries out one node of a run and describes the step for the journal: a
 * trigger goes on, a condition picks its port, an action makes its change,
 * an actor starts its wait, a sub-process asks for the run it calls and waits
 * for it (SubProcessCall), a loop over items starts its first child runs and
 * waits for them all (LoopOver; an empty list goes on by `done`), a connector action asks for its call and waits for
 * its result (ConnectorAction), a transform computes values into the run's vars (TransformStep) and a timer waits until its due time (outputs
 * `dueAt`), or goes on by `done` at once when the time has passed. A step
 * that fails is described as failed, with its error class and message as
 * outputs (`class`, `message`; ErrorPorts); it never throws, except when the
 * worker interrupts it (time budget, shutdown), which the job must see. The inline WorkflowRunner and the durable step job
 * (WorkflowStepJob) both take their steps here.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStep
{
    /**
     * The `error.message` a step reads after a failure whose own message is not written for users (errorOutputs).
     */
    public const UNEXPECTED_MESSAGE = 'The step failed unexpectedly.';

    /**
     * @var ActionCatalog
     */
    private $actions;

    /**
     * @var ActorCatalog
     */
    private $actors;

    /**
     * @var ConditionEvaluator
     */
    private $conditions;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var WorkflowTimer
     */
    private $timers;

    /**
     * @var SubProcessCall
     */
    private $calls;

    /**
     * @var LoopOver
     */
    private $loops;

    /**
     * @var ConnectorAction
     */
    private $connectors;

    /**
     * @var TransformStep
     */
    private $transforms;

    /**
     * @var StepWriteMeter
     */
    private $writes;

    /**
     * @param ActionCatalog|null $actions
     * @param ActorCatalog|null  $actors
     * @param UserSelector|null  $users
     * @param WorkflowTimer|null $timers
     * @param SubProcessCall|null $calls
     * @param LoopOver|null       $loops
     * @param ConnectorAction|null $connectors
     * @param TransformStep|null   $transforms
     * @param StepWriteMeter|null  $writes
     */
    public function __construct(
        ?ActionCatalog $actions = null,
        ?ActorCatalog $actors = null,
        ?UserSelector $users = null,
        ?WorkflowTimer $timers = null,
        ?SubProcessCall $calls = null,
        ?LoopOver $loops = null,
        ?ConnectorAction $connectors = null,
        ?TransformStep $transforms = null,
        ?StepWriteMeter $writes = null
    ) {
        $users = $users ?: new UserSelector();
        $this->expressions = new ExpressionResolver($users->functions());
        $this->conditions = new ConditionEvaluator($this->expressions);
        $this->actions = $actions ?: new ActionCatalog(new WorkflowRecords(), $users, $this->expressions);
        $this->actors = $actors
            ?: new ActorCatalog(new WorkflowRecords(), $users, $this->expressions, new ActorSteps());
        $config = RuntimeConfig::fromSettings();
        $this->timers = $timers ?: new WorkflowTimer($this->expressions, $config->timerMaxDays());
        $this->calls = $calls ?: new SubProcessCall(null, null, $this->expressions);
        $this->connectors = $connectors ?: new ConnectorAction(null, $this->expressions);
        $this->transforms = $transforms ?: new TransformStep();
        $this->writes = $writes ?: new StepWriteMeter();
        $this->loops = $loops
            ?: new LoopOver($this->calls, $this->expressions, $config->loopMaxItems(), $config->loopMaxParallel(), LimitResolver::fromConfig());
    }

    /**
     * Carries out one node and describes the step.
     *
     * @param  array      $node
     * @param  RunContext $context
     * @param  int        $sequence
     * @return array id, sequence, nodeId, category, kind, status, port, inputs, outputs, error, startedAt,
     *               finishedAt, durationMs, dbWrites (null outside a transaction), and for a completed
     *               transform step the run's vars (vars)
     * @throws WorkerStopping|JobTimeBudgetExceeded When the worker interrupts the step.
     */
    public function take(array $node, RunContext $context, $sequence)
    {
        $started = microtime(true);
        $writtenBefore = $this->writes->written();
        $startedAt = RunJournal::now();
        $context->step = ['id' => create_guid(), 'nodeId' => (string) $node['id']];
        $port = null;
        $outputs = [];
        $error = null;

        try {
            list($port, $outputs) = $this->carryOut($node, $context);
        } catch (WorkerStopping | JobTimeBudgetExceeded $interrupt) {
            throw $interrupt;
        } catch (WorkflowStepException $e) {
            $error = $e->getMessage();
            $outputs = self::errorOutputs($e);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $outputs = self::errorOutputs($e);
            $this->log('error', "Workflow {$context->workflow['id']} step {$node['id']} failed: {$error}");
        }

        if ($error !== null) {
            $status = RunStatus::FAILED;
        } elseif ($node['category'] === NodeKindCatalog::ACTOR
            || ($node['category'] === NodeKindCatalog::TIMER && $port === null)
            || NodeKindCatalog::callsSubProcess($node['category'], $node['kind'])
            || ConnectorAction::waits($node['category'], $node['kind'])
            || (NodeKindCatalog::loopsOver($node['category'], $node['kind']) && $port === null)) {
            $status = RunStatus::WAITING;
        } else {
            $status = RunStatus::COMPLETED;
        }

        $step = [
            'id' => $context->step['id'],
            'sequence' => $sequence,
            'nodeId' => $node['id'],
            'category' => $node['category'],
            'kind' => $node['kind'],
            'status' => $status,
            'port' => $error === null ? $port : null,
            'inputs' => $this->inputs($node['config'], $context),
            'outputs' => $outputs,
            'error' => $error,
            'startedAt' => $startedAt,
            'finishedAt' => RunJournal::now(),
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
            // The rows the step wrote in its transaction (Workflows D-013); null when none is open.
            'dbWrites' => $this->writes->since($writtenBefore),
        ];
        if ($error === null && TransformStep::is($node['category'], $node['kind'])) {
            // The journal stores the run's vars with the step (Workflows D-019).
            $step['vars'] = $context->vars;
        }

        return $step;
    }

    /**
     * @param  array      $node
     * @param  RunContext $context
     * @return array [port taken (null ends the run, or for an actor, a sub-process or a timer waits), outputs]
     * @throws WorkflowStepException
     */
    private function carryOut(array $node, RunContext $context)
    {
        switch ($node['category']) {
            case NodeKindCatalog::TRIGGER:
                return ['next', []];
            case NodeKindCatalog::CONDITION:
                $transform = TransformContext::forRun($context);
                $port = $node['kind'] === 'switch'
                    ? $this->conditions->switchPort($node['config'], $context->values(), $transform)
                    : $this->conditions->filter($node['config'], $context->values(), $transform);
                return [$port, []];
            case NodeKindCatalog::ACTOR:
                return [null, $this->actors->actor($node['kind'])->run($node['config'], $context)];
            case NodeKindCatalog::TIMER:
                return $this->timer($node, $context);
            case NodeKindCatalog::FLOW:
                if (NodeKindCatalog::callsSubProcess($node['category'], $node['kind'])) {
                    // A sub-process waits for the run it calls (SubProcessCall, SubProcessReturn).
                    return [null, $this->calls->prepare($node['config'], $context)];
                }
                if (NodeKindCatalog::loopsOver($node['category'], $node['kind'])) {
                    // A loop waits for its child runs (LoopOver, LoopProgress), or goes on at once over no items.
                    return $this->loops->prepare($node['config'], $context);
                }
                // A split goes on by its port into every branch, a join (once its branches arrived) by `done`.
                return [NodeKindCatalog::flowPort($node['kind']), []];
            case NodeKindCatalog::ACTION:
                if ($node['kind'] === NodeKindCatalog::END) {
                    return [null, []];
                }
                if (TransformStep::is($node['category'], $node['kind'])) {
                    return [TransformStep::PORT, $this->transforms->run($node['config'], $context)];
                }
                if (ConnectorAction::waits($node['category'], $node['kind'])) {
                    // A connector action waits for its integration.execute call (ConnectorAction).
                    return [null, $this->connectors->prepare($node['config'], $context)];
                }
                return ['next', $this->actions->action($node['kind'])->run($node['config'], $context)];
        }

        throw new WorkflowStepException("{$node['category']} step {$node['kind']} cannot run yet.");
    }

    /**
     * A timer waits (no port) until its due time, or goes on by `done` when the time has passed.
     *
     * @param  array      $node
     * @param  RunContext $context
     * @return array [port, outputs]
     * @throws WorkflowStepException
     */
    private function timer(array $node, RunContext $context)
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $dueAt = $this->timers->dueAt($node['kind'], $node['config'], $context->values(), $now);
        $outputs = ['dueAt' => $dueAt->format('Y-m-d H:i:s')];

        return [$dueAt > $now ? null : NodeKindCatalog::TIMER_PORT, $outputs];
    }

    /**
     * What a failed step records as its outputs, and the next steps read as `error` (Workflows D-008): the error's
     * class (ErrorPorts) and its message. Only a WorkflowStepException's or a JobError's message is written for the
     * workflow's users; any other error's message may carry internals (SQL, hosts, paths), so it is kept to the log
     * and the step reads UNEXPECTED_MESSAGE. A WorkflowStepException may add outputs of its own (such as `linked`,
     * Integrations D-027), which never replace the class and message.
     *
     * @param  \Throwable $error
     * @return array class, message, and the exception's own outputs
     */
    private static function errorOutputs(\Throwable $error)
    {
        $written = $error instanceof WorkflowStepException || $error instanceof JobError;
        $message = $written ? $error->getMessage() : self::UNEXPECTED_MESSAGE;

        $outputs = ['class' => ErrorPorts::classOf($error), 'message' => $message];

        return $error instanceof WorkflowStepException ? $outputs + $error->outputs() : $outputs;
    }

    /**
     * The node's settings with their expressions resolved, as far as they resolve.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return array
     */
    private function inputs(array $config, RunContext $context)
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
     * @param  string $level
     * @param  string $message
     * @return void
     */
    private function log($level, $message)
    {
        global $logger;

        if ($logger) {
            $logger->$level($message);
        }
    }
}
