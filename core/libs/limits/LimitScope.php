<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Phalcon\Mvc\ModelInterface;

/**
 * What is in play when a limit is resolved: the override values of the connector, workspace, connection, workflow
 * and job kind involved, each a map of limit key => raw value. The caller passes them in; a layer that is not in
 * play is simply left empty. Immutable: each with*() returns a new scope.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class LimitScope
{
    /**
     * The override layers in the order they apply after the system layer; a later one wins.
     */
    public const ORDER = [
        LimitDefinition::LAYER_CONNECTOR,
        LimitDefinition::LAYER_WORKSPACE,
        LimitDefinition::LAYER_CONNECTION,
        LimitDefinition::LAYER_WORKFLOW,
        LimitDefinition::LAYER_JOB_KIND,
    ];

    /**
     * @var array<string, array> layer => [key => raw value]
     */
    private array $overrides = [];

    /**
     * An empty scope: only the system layer applies.
     *
     * @return self
     */
    public static function system(): self
    {
        return new self();
    }

    /**
     * The scope of a workspace: its own `limits` override (Limits D-002).
     *
     * @param ModelInterface $workspace
     * @return self
     */
    public static function forWorkspace(ModelInterface $workspace): self
    {
        return self::system()->withWorkspace(self::overridesOf($workspace));
    }

    /**
     * The scope of a workflow: its workspace's override, when given, then its own.
     *
     * @param ModelInterface $workflow
     * @param ModelInterface|null $workspace The workflow's workspace; null leaves that layer out
     * @return self
     */
    public static function forWorkflow(ModelInterface $workflow, ?ModelInterface $workspace = null): self
    {
        $scope = $workspace !== null ? self::forWorkspace($workspace) : self::system();

        return $scope->withWorkflow(self::overridesOf($workflow));
    }

    /**
     * The scope of a connection: its connector's defaults and its workspace's override, when given, then its own.
     *
     * @param ModelInterface $connection
     * @param ModelInterface|null $workspace The connection's workspace; null leaves that layer out
     * @param ConnectorLimits|null $connectorLimits The connector's limits(); null leaves that layer out
     * @return self
     */
    public static function forConnection(
        ModelInterface $connection,
        ?ModelInterface $workspace = null,
        ?ConnectorLimits $connectorLimits = null
    ): self {
        $scope = $workspace !== null ? self::forWorkspace($workspace) : self::system();
        if ($connectorLimits !== null) {
            $scope = $scope->withConnectorLimits($connectorLimits);
        }

        return $scope->withConnection(self::overridesOf($connection));
    }

    /**
     * The connector's declared defaults.
     *
     * @param array $values key => raw value
     * @return self
     */
    public function withConnector(array $values): self
    {
        return $this->with(LimitDefinition::LAYER_CONNECTOR, $values);
    }

    /**
     * The connector's declared defaults, read from its limits().
     *
     * @param ConnectorLimits $limits
     * @return self
     */
    public function withConnectorLimits(ConnectorLimits $limits): self
    {
        return $this->withConnector([
            'external.connectTimeoutSeconds' => $limits->connectTimeoutSeconds(),
            'external.totalTimeoutSeconds' => $limits->totalTimeoutSeconds(),
            'inbound.payloadBytes' => $limits->maxWebhookBytes(),
            'connection.concurrency' => $limits->concurrencyPerConnection(),
        ]);
    }

    public function withWorkspace(array $values): self
    {
        return $this->with(LimitDefinition::LAYER_WORKSPACE, $values);
    }

    public function withConnection(array $values): self
    {
        return $this->with(LimitDefinition::LAYER_CONNECTION, $values);
    }

    public function withWorkflow(array $values): self
    {
        return $this->with(LimitDefinition::LAYER_WORKFLOW, $values);
    }

    public function withJobKind(array $values): self
    {
        return $this->with(LimitDefinition::LAYER_JOB_KIND, $values);
    }

    /**
     * The raw override a layer sets for a key, or null when it sets none.
     *
     * @param string $layer
     * @param string $key
     * @return mixed
     */
    public function value(string $layer, string $key)
    {
        return $this->overrides[$layer][$key] ?? null;
    }

    /**
     * @param ModelInterface $record
     * @return array
     */
    private static function overridesOf(ModelInterface $record): array
    {
        return LimitOverrides::read($record->readAttribute('limits'));
    }

    /**
     * @param string $layer
     * @param array $values
     * @return self
     */
    private function with(string $layer, array $values): self
    {
        $scope = clone $this;
        $scope->overrides[$layer] = $values;

        return $scope;
    }
}
