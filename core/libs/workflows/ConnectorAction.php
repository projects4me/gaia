<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\Execution\ExecuteRequest;
use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Links\LinkSubject;

/**
 * The connector_action node of an integration flow (Workflows D-015; Process Platform — Integration platform PP-008):
 * it calls an operation of a connection by name, never raw HTTP or a token. Its config is `connection` (a connection
 * name in the workflow's workspace), `operation`, `inputs` (name => value or expression) and `linkRecord` (optional,
 * true by default): whether the call names the run's record (RunContext::record) as its link subject, so an
 * operation that creates or targets a linked remote record reads and writes that record's link (Integrations D-014).
 *
 * A step resolves the connection and the operation (ConnectorOperations) and its inputs, asks for the
 * integration.execute call (RunContext::requestConnectorCall, queued by WorkflowStepJob with the wait) and waits. The
 * call's idempotency key is the step id, so a retried call is one call to the remote. The execute job resumes the step
 * (ConnectorStepResumer) by `done` with the operation's output, by a business outcome's port with its output, or with
 * the failure's class through the step's error ports. A connection or operation that is gone fails the step
 * `non_retryable` before anything is called.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorAction
{
    /**
     * The node kind.
     */
    public const KIND = 'connector_action';

    /**
     * The port a step goes on by when the operation returned its output.
     */
    public const DONE = 'done';

    /**
     * What a waiting step records about its call, under this outputs key.
     */
    public const KEY = 'connector';

    /**
     * The setting that switches the link subject off when false.
     */
    public const LINK_RECORD = 'linkRecord';

    /**
     * Why a business workflow cannot use the kind (Workflows D-005, D-015).
     */
    public const BUSINESS_REFUSAL = 'Only an integration flow can use connector_action nodes.';

    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @param ConnectorOperations|null $operations
     * @param ExpressionResolver|null  $expressions Resolves the inputs
     */
    public function __construct(?ConnectorOperations $operations = null, ?ExpressionResolver $expressions = null)
    {
        $this->operations = $operations ?: new ConnectorOperations();
        $this->expressions = $expressions ?: new ExpressionResolver();
    }

    /**
     * Ask for the step's call and describe its wait.
     *
     * @param  array      $config  connection, operation, inputs, linkRecord
     * @param  RunContext $context The run at the step; its step id is set
     * @return array The waiting step's outputs: the call under KEY (connectionId, operation, sideEffect)
     * @throws WorkflowStepException When the workflow is not an integration flow, or the connection or operation is
     *                               gone
     */
    public function prepare(array $config, RunContext $context)
    {
        if (!WorkflowKind::isIntegrationFlow($context->workflow['kind'] ?? null)) {
            throw new WorkflowStepException(self::BUSINESS_REFUSAL);
        }
        $name = (string) ($config['connection'] ?? '');
        $connection = $this->operations->connection($context->workflow['workspaceId'] ?? null, $name);
        if ($connection === null) {
            throw new WorkflowStepException("The connection {$name} is not in the workflow's workspace.");
        }
        $operationName = (string) ($config['operation'] ?? '');
        $operation = $this->operations->operation($connection, $operationName);
        if ($operation === null) {
            throw new WorkflowStepException("The connection {$name} has no operation {$operationName}.");
        }
        $stepId = (string) $context->step['id'];
        $context->requestConnectorCall(new ExecuteRequest(
            $connection['id'],
            $operationName,
            $this->inputs($config, $context),
            $stepId,
            $stepId,
            self::linkSubject($config, $context)
        ));

        return [self::KEY => [
            'connectionId' => $connection['id'],
            'operation' => $operationName,
            'sideEffect' => $operation->sideEffect(),
        ]];
    }

    /**
     * The Gaia record a step's call links: the run's record, unless the node's linkRecord setting is false.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return LinkSubject|null
     */
    public static function linkSubject(array $config, RunContext $context): ?LinkSubject
    {
        if (($config[self::LINK_RECORD] ?? true) === false) {
            return null;
        }
        $record = $context->record();

        return $record === null ? null : LinkSubject::maybe($record['type'], $record['id']);
    }

    /**
     * The job key of a step's call: one live call per step, apart from the step's resume job, which the step id keys.
     *
     * @param  string $stepId
     * @return string
     */
    public static function jobKey(string $stepId): string
    {
        return IntegrationExecuteJob::KIND . ':' . $stepId;
    }

    /**
     * Whether a node of this kind waits for its call.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function waits($category, $kind)
    {
        return NodeKindCatalog::hasOutcomePorts($category, $kind);
    }

    /**
     * The inputs, resolved against the run.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return array
     */
    private function inputs(array $config, RunContext $context)
    {
        $inputs = [];
        foreach (is_array($config['inputs'] ?? null) ? $config['inputs'] : [] as $name => $setting) {
            $inputs[(string) $name] = $this->expressions->resolve($setting, $context->values(), TransformContext::forRun($context));
        }

        return $inputs;
    }
}
