<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\MVC\Models\Integrationconnection;
use Gaia\MVC\Models\Workflow;
use Gaia\MVC\Models\Workspace;
use Phalcon\Di\Di;
use Phalcon\Mvc\ModelInterface;

/**
 * Builds the {@see LimitScope} of saved connections, workflows or workspaces (Limits D-002): loads the records and
 * their workspaces in one query each and, for connections, the connector's declared limits.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RecordLimitScopes
{
    /**
     * The model class of each layer that keeps an override on its records.
     */
    private const MODELS = [
        LimitDefinition::LAYER_CONNECTION => Integrationconnection::class,
        LimitDefinition::LAYER_WORKFLOW => Workflow::class,
        LimitDefinition::LAYER_WORKSPACE => Workspace::class,
    ];

    /**
     * The scope of every record of the layer found by id; ids not found are left out.
     *
     * @param string $layer One of the layers in MODELS
     * @param string[] $ids
     * @return array<string, LimitScope> id => scope
     */
    public function scopes(string $layer, array $ids): array
    {
        $records = $this->find(self::MODELS[$layer] ?? null, $ids);
        if ($layer === LimitDefinition::LAYER_WORKSPACE) {
            return array_map([LimitScope::class, 'forWorkspace'], $records);
        }

        $workspaces = $this->find(Workspace::class, array_map(function (ModelInterface $record) {
            return (string) $record->readAttribute('workspaceId');
        }, $records));

        $scopes = [];
        foreach ($records as $id => $record) {
            $workspace = $workspaces[(string) $record->readAttribute('workspaceId')] ?? null;
            $scopes[$id] = $layer === LimitDefinition::LAYER_CONNECTION
                ? LimitScope::forConnection($record, $workspace, $this->connectorLimits($record))
                : LimitScope::forWorkflow($record, $workspace);
        }

        return $scopes;
    }

    /**
     * @param string|null $modelClass
     * @param string[] $ids
     * @return array<string, ModelInterface> id => record
     */
    protected function find(?string $modelClass, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'strlen')));
        if ($modelClass === null || $ids === []) {
            return [];
        }

        $records = [];
        foreach ($modelClass::find(['conditions' => 'id IN ({ids:array})', 'bind' => ['ids' => $ids]]) as $record) {
            $records[(string) $record->readAttribute('id')] = $record;
        }

        return $records;
    }

    /**
     * The declared limits of a connection's connector, or null when it is not registered.
     *
     * @param ModelInterface $connection
     * @return ConnectorLimits|null
     */
    protected function connectorLimits(ModelInterface $connection): ?ConnectorLimits
    {
        $key = (string) $connection->readAttribute('connectorKey');
        $version = (string) $connection->readAttribute('connectorVersion');
        $di = Di::getDefault();
        if ($di === null || !$di->has(ConnectorRegistry::SERVICE)) {
            return null;
        }
        $registry = $di->getShared(ConnectorRegistry::SERVICE);
        if (!$registry->has($key, $version)) {
            return null;
        }

        return $registry->get($key, $version)->limits();
    }
}
