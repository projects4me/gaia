<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\MVC\Models\Integrationconnection;
use Gaia\MVC\Models\Workspace;
use Phalcon\Di\Di;
use Phalcon\Mvc\ModelInterface;

/**
 * Writes the effective concurrency of the external lane's keys to the runtime (Integrations D-006): the cap of
 * connection:<id> is the connection's connection.concurrency and the cap of workspace:<id> its
 * workspace.externalConcurrency, each resolved with the connector, workspace and connection overrides. The runtime
 * reads the caps from runtime_keys, so they are written when a connection, a workspace or a system limit changes and
 * when a worker starts. A deleted record's cap is cleared. Idempotent.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeKeyCaps
{
    /**
     * @var JobQueue
     */
    private $queue;

    /**
     * @var LimitResolver
     */
    private $resolver;

    /**
     * @var RecordLimitScopes
     */
    private $scopes;

    /**
     * @param JobQueue               $queue
     * @param LimitResolver|null     $resolver Defaults to the configured catalog and system values
     * @param RecordLimitScopes|null $scopes
     */
    public function __construct(JobQueue $queue, ?LimitResolver $resolver = null, ?RecordLimitScopes $scopes = null)
    {
        $this->queue = $queue;
        $this->resolver = $resolver ?: LimitResolver::fromConfig();
        $this->scopes = $scopes ?: new RecordLimitScopes();
    }

    /**
     * The caps on the shared `db` connection, so a save's cap joins the save's transaction.
     *
     * @return self
     */
    public static function onSharedConnection(): self
    {
        return new self(new PostgresJobQueue(Di::getDefault()->getShared('db'), RuntimeConfig::fromSettings()));
    }

    /**
     * The cap of one connection's key, from the saved record; a deleted connection's is cleared.
     *
     * @param ModelInterface $connection
     * @return void
     */
    public function syncConnection(ModelInterface $connection): void
    {
        $id = (string) $connection->readAttribute('id');
        if ($this->isGone($connection)) {
            $this->queue->setKeyCap(IntegrationExecuteJob::concurrencyKey($id), null);
            return;
        }
        $this->syncConnections([$id]);
    }

    /**
     * The cap of one workspace's key; a deleted workspace's is cleared.
     *
     * @param ModelInterface $workspace
     * @return void
     */
    public function syncWorkspace(ModelInterface $workspace): void
    {
        $id = (string) $workspace->readAttribute('id');
        if ($this->isGone($workspace)) {
            $this->queue->setKeyCap(IntegrationExecuteJob::groupKey($id), null);
            return;
        }
        $this->syncWorkspaces([$id]);
    }

    /**
     * Every connection's and every workspace's cap, as after a system limit changed or a worker started.
     *
     * @return int How many keys were written
     */
    public function syncAll(): int
    {
        return $this->syncConnections($this->ids(Integrationconnection::class))
            + $this->syncWorkspaces($this->ids(Workspace::class));
    }

    /**
     * @param string[] $ids
     * @return int
     */
    private function syncConnections(array $ids): int
    {
        $written = 0;
        foreach ($this->scopes->scopes(LimitDefinition::LAYER_CONNECTION, $ids) as $id => $scope) {
            $written++;
            $this->queue->setKeyCap(
                IntegrationExecuteJob::concurrencyKey((string) $id),
                (int) $this->resolver->effective('connection.concurrency', $scope)
            );
        }

        return $written;
    }

    /**
     * @param string[] $ids
     * @return int
     */
    private function syncWorkspaces(array $ids): int
    {
        $written = 0;
        foreach ($this->scopes->scopes(LimitDefinition::LAYER_WORKSPACE, $ids) as $id => $scope) {
            $written++;
            $this->queue->setKeyCap(
                IntegrationExecuteJob::groupKey((string) $id),
                (int) $this->resolver->effective('workspace.externalConcurrency', $scope)
            );
        }

        return $written;
    }

    /**
     * @param ModelInterface $record
     * @return bool
     */
    private function isGone(ModelInterface $record): bool
    {
        return !empty($record->isDeleting) || (string) $record->readAttribute('deleted') === '1';
    }

    /**
     * @param string $modelClass
     * @return string[]
     */
    protected function ids(string $modelClass): array
    {
        $ids = [];
        foreach ($modelClass::find([
            'columns' => 'id',
            'conditions' => 'deleted = :deleted:',
            'bind' => ['deleted' => '0'],
        ]) as $row) {
            $ids[] = (string) $row->id;
        }

        return $ids;
    }
}
