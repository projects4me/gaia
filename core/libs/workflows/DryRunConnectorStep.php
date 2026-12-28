<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Links\LinkStore;
use Gaia\Libraries\Integrations\Links\LinkSubject;
use Gaia\Libraries\Integrations\Links\OperationLinks;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Runtime\NonRetryableJobError;

/**
 * Takes a connector_action step of a dry run without calling the connection (Workflows D-013, D-015): it resolves the
 * connection, operation and inputs as the real step does (ConnectorAction), checks the connection is in the
 * workflow's workspace and not disabled, and records the effect `{type: connector_request, connectionId, connector,
 * operation, sideEffect, request}` where `request` is Connector::preview, masked (Integrations D-010).
 *
 * An operation that creates or targets a linked remote record reads the link of the run's record as the real call does
 * (Integrations D-014, OperationLinks): when there is one the effect also carries `link` {role, remoteType, remoteId,
 * remoteKey, remoteUrl}, and a targets call without a remoteId of its own is previewed with the link's. When the caller
 * chooses no port, the link settles it as in the real call: a linked create goes on by already_linked with the link as
 * output, and a targets call with no remoteId and no link by not_linked when declared, else it fails non-retryable.
 *
 * The step goes on by the port the caller chose in outcomes (`done`, a business outcome the operation declares, or an
 * error port `error:<class>`, which fails the step as such a failure would), else:
 * - external_write: by `done`, with no output;
 * - external_read: by `done`, with the operation's sample output.
 * Outputs the caller gives with the port ({port, outputs}) replace the sample. A live read is out of scope.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunConnectorStep
{
    /**
     * The effect of a connector step: the request it would send.
     */
    public const CONNECTOR_REQUEST = 'connector_request';

    /**
     * @var ConnectorOperations
     */
    private $operations;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @var OperationLinks|null
     */
    private $links;

    /**
     * @param ConnectorOperations $operations
     * @param ExpressionResolver  $expressions Resolves the inputs
     * @param OperationLinks|null $links       Reads the run's record's links; on the shared connection when null
     */
    public function __construct(ConnectorOperations $operations, ExpressionResolver $expressions, ?OperationLinks $links = null)
    {
        $this->operations = $operations;
        $this->expressions = $expressions;
        $this->links = $links;
    }

    /**
     * @param  array      $node
     * @param  RunContext $context
     * @param  array      $outcomes Node id => port, or {port, outputs}
     * @return array {port, outputs, effect}
     * @throws DryRunRefusal         When the connection or operation cannot be used, or the chosen outcome is not a port
     * @throws DryRunChosenFailure   When the caller chose an error port
     * @throws WorkflowStepException When an input does not resolve, as in a real run
     * @throws \Gaia\Libraries\Runtime\JobError When the connector refuses the input (its error class)
     */
    public function take(array $node, RunContext $context, array $outcomes)
    {
        $config = $node['config'];
        if (!WorkflowKind::isIntegrationFlow($context->workflow['kind'] ?? null)) {
            throw new DryRunRefusal(ConnectorAction::BUSINESS_REFUSAL, 422);
        }
        $name = (string) ($config['connection'] ?? '');
        $connection = $this->operations->connection($context->workflow['workspaceId'] ?? null, $name);
        if ($connection === null) {
            throw new DryRunRefusal("The connection {$name} is not in the workflow's workspace.", 422);
        }
        $operationName = (string) ($config['operation'] ?? '');
        $operation = $this->operations->operation($connection, $operationName);
        $connector = $this->operations->connector($connection);
        if ($connector === null) {
            throw new DryRunRefusal("The connector of the connection {$name} is not available.", 422);
        }
        if ($operation === null) {
            throw new DryRunRefusal("The connection {$name} has no operation {$operationName}.", 422);
        }
        $open = $this->open($connection['id'], $name);
        $inputs = $this->inputs($config, $context);
        $link = $operation->link();
        $linked = null;
        $default = [ConnectorAction::DONE, null, null];
        if ($link !== null && ($link->isCreates() || OperationLinks::needsTarget($operation, $inputs))) {
            $subject = ConnectorAction::linkSubject($config, $context);
            $linked = $this->links()->find($connection['id'], $operation, $subject);
            $default = $this->linkDefault($operationName, $operation, $subject, $linked);
            if ($linked !== null && $link->isTargets()) {
                $inputs = OperationLinks::withTarget($inputs, $linked);
            }
        }
        try {
            $request = $connector->preview(
                $operationName,
                $inputs,
                new ExecutionContext($open, (string) $context->step['id'])
            )->toArray();
        } catch (ConnectorError $refused) {
            // The connector's own refusal is a failed step of its class, as the real call's failure is.
            throw $refused->toJobError();
        }

        list($port, $outputs) = $this->outcome($node, $operation->businessOutcomes(), $outcomes, $default);
        if ($outputs === null) {
            $outputs = $operation->sideEffect() === SideEffectClass::EXTERNAL_READ ? ($operation->sampleOutput() ?? []) : [];
        }

        $effect = [
            'type' => self::CONNECTOR_REQUEST,
            'connectionId' => $connection['id'],
            'connector' => $connection['connectorKey'],
            'operation' => $operationName,
            'sideEffect' => $operation->sideEffect(),
            'request' => $request,
        ];
        if ($linked !== null) {
            $effect['link'] = ['role' => $link->role(), 'remoteType' => $link->remoteType()] + OperationLinks::output($linked);
        }

        return ['port' => $port, 'outputs' => $outputs, 'effect' => $effect];
    }

    /**
     * The port a link settles when the caller chooses none, as the real call would (IntegrationExecution): a creates
     * call whose record is linked ends in already_linked with the link as output; a targets call with no remoteId and
     * no link ends in not_linked when the operation declares it, else fails non-retryable.
     *
     * @param  string                   $operationName
     * @param  OperationDescriptor      $operation An operation with a link role
     * @param  LinkSubject|null         $subject
     * @param  array|null               $linked
     * @return array [port, outputs|null, string|null: the non-retryable failure the call would end in]
     */
    private function linkDefault(string $operationName, OperationDescriptor $operation, ?LinkSubject $subject, ?array $linked): array
    {
        $link = $operation->link();
        if ($link->isCreates()) {
            return $linked === null
                ? [ConnectorAction::DONE, null, null]
                : [OperationLink::ALREADY_LINKED, OperationLinks::output($linked), null];
        }
        if ($linked !== null) {
            return [ConnectorAction::DONE, null, null];
        }
        if ($operation->declaresOutcome(OperationLink::NOT_LINKED)) {
            return [OperationLink::NOT_LINKED, [], null];
        }

        return [ConnectorAction::DONE, null, OperationLinks::missingTarget($operationName, $link, $subject)];
    }

    /**
     * @return OperationLinks
     */
    private function links()
    {
        if ($this->links === null) {
            $this->links = new OperationLinks(new LinkStore(\Phalcon\Di\Di::getDefault()->getShared('db')));
        }

        return $this->links;
    }

    /**
     * @param  string $id
     * @param  string $name
     * @return \Gaia\Libraries\Integrations\ConnectorConnection
     * @throws DryRunRefusal When the connection is disabled, gone or its credentials cannot be opened
     */
    private function open($id, $name)
    {
        try {
            $open = $this->operations->openConnection($id);
        } catch (\RuntimeException $sealed) {
            throw new DryRunRefusal("The credentials of the connection {$name} cannot be opened.", 422);
        }
        if ($open === null) {
            throw new DryRunRefusal("The connection {$name} is not in the workflow's workspace.", 422);
        }
        if ($open['status'] === ConnectionStatus::DISABLED) {
            throw new DryRunRefusal("The connection {$name} is disabled.", 422);
        }

        return $open['connection'];
    }

    /**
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

    /**
     * The port the caller chose, with the outputs given for it.
     *
     * @param  array    $node
     * @param  string[] $declared The operation's business outcomes
     * @param  array    $outcomes
     * @param  array    $default  [port, outputs|null, failure|null] when the caller chooses none (linkDefault)
     * @return array [port, outputs|null: null when none were given]
     * @throws DryRunRefusal       When the chosen port is not one the step has
     * @throws DryRunChosenFailure When it is an error port
     * @throws NonRetryableJobError When the caller chose none and the link leaves the call without a target
     */
    private function outcome(array $node, array $declared, array $outcomes, array $default)
    {
        $chosen = $outcomes[$node['id']] ?? null;
        $outputs = null;
        if (is_array($chosen)) {
            $outputs = isset($chosen['outputs']) && is_array($chosen['outputs']) ? $chosen['outputs'] : null;
            $chosen = $chosen['port'] ?? null;
        }
        if ($chosen === null || $chosen === '') {
            if ($default[2] !== null) {
                throw new NonRetryableJobError($default[2]);
            }

            return [$default[0], $outputs ?? $default[1]];
        }
        if (is_string($chosen) && strpos($chosen, ErrorPorts::PREFIX) === 0
            && in_array(substr($chosen, strlen(ErrorPorts::PREFIX)), ErrorPorts::CLASSES, true)) {
            throw new DryRunChosenFailure(substr($chosen, strlen(ErrorPorts::PREFIX)));
        }
        if ($chosen === ErrorPorts::CATCH_ALL) {
            throw new DryRunChosenFailure(ErrorPorts::NON_RETRYABLE);
        }
        if (!is_string($chosen) || !in_array($chosen, array_merge([ConnectorAction::DONE], $declared), true)) {
            throw new DryRunRefusal("Step {$node['id']} has no outcome " . var_export($chosen, true) . '.', 422);
        }

        return [$chosen, $outputs];
    }
}
