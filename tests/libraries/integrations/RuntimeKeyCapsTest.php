<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Execution\ExecuteRequest;
use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCaps;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCapsSync;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Limits\RecordLimitScopes;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\SideEffectClass;
use Gaia\Tests\Libraries\Limits\FakeSystemLimitValues;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The effective concurrency of connections and workspaces is written to runtime_keys and honoured by the queue
 * (Integrations D-006). The records' overrides are given by a fake scope source, the queue is the real one.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeKeyCapsTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[] The ids this test made up
     */
    private $ids = [];

    /**
     * @var string
     */
    private $workspace;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->workspace = create_guid();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $ids = array_merge($this->ids, [$this->workspace]);
        $this->db->execute(
            'DELETE FROM jobs WHERE "concurrencyKey" = ANY (string_to_array(?, \',\'))',
            [implode(',', array_map([IntegrationExecuteJob::class, 'concurrencyKey'], $ids))]
        );
        foreach ($ids as $id) {
            $this->db->execute(
                'DELETE FROM runtime_keys WHERE "key" IN (?, ?)',
                [IntegrationExecuteJob::concurrencyKey($id), IntegrationExecuteJob::groupKey($id)]
            );
        }
        $this->db->close();
    }

    /**
     * An open circuit keeps its key's cap at 1 through a sync, so its half-open circuit runs one probe (D-009); its
     * opening sets 1 and its closing restores the effective cap.
     *
     * @return void
     */
    public function testAnOpenCircuitCapsItsKeyAtOne()
    {
        $this->ids = [create_guid(), create_guid()];
        [$open, $closed] = $this->ids;
        $caps = $this->caps($this->queue(), [$open => 3, $closed => 3], [], [$open]);

        $key = [IntegrationExecuteJob::class, 'concurrencyKey'];
        $caps->syncAll();
        $this->assertSame([1, 3], [$this->cap($key($open)), $this->cap($key($closed))]);

        $caps->circuitClosed($open);
        $this->assertSame(3, $this->cap($key($open)));

        $caps->circuitOpened($closed);
        $this->assertSame(1, $this->cap($key($closed)));
    }

    /**
     * A connection overridden to 3 runs three calls at once while its neighbour runs the default 2.
     *
     * @return void
     */
    public function testConnectionOverrideIsItsCap()
    {
        $three = $this->connection();
        $two = $this->connection();
        $queue = $this->queue();
        $this->caps($queue, [$three => 3], [$this->workspace => 10])->syncAll();

        foreach ([$three, $two] as $connection) {
            for ($i = 0; $i < 4; $i++) {
                $this->enqueue($queue, $connection);
            }
        }

        $claimed = $queue->claim(SideEffectClass::LANE_EXTERNAL, 'w1', 20);
        $counts = array_count_values(array_column($claimed, 'concurrencyKey'));
        $this->assertSame(3, $counts[IntegrationExecuteJob::concurrencyKey($three)]);
        $this->assertSame(2, $counts[IntegrationExecuteJob::concurrencyKey($two)]);
    }

    /**
     * A workspace at its cap of 4 makes a fifth connection's job wait.
     *
     * @return void
     */
    public function testWorkspaceAtItsCapMakesAnotherConnectionWait()
    {
        $connections = [$this->connection(), $this->connection(), $this->connection()];
        $queue = $this->queue();
        $this->caps($queue, [], [])->syncAll();

        foreach ([0, 0, 1, 1, 2] as $index) {
            $this->enqueue($queue, $connections[$index]);
        }

        $claimed = $queue->claim(SideEffectClass::LANE_EXTERNAL, 'w1', 20);
        $this->assertCount(4, $claimed, 'the workspace default is 4');
        $this->assertSame(
            4,
            (int) $this->db->fetchColumn('SELECT cap FROM runtime_keys WHERE "key" = ?', [IntegrationExecuteJob::groupKey($this->workspace)])
        );
    }

    /**
     * A workspace's override is its cap, and a deleted record's cap is cleared.
     *
     * @return void
     */
    public function testWorkspaceOverrideIsItsCapAndDeleteClearsIt()
    {
        $connection = $this->connection();
        $queue = $this->queue();
        $caps = $this->caps($queue, [], [$this->workspace => 6]);
        $caps->syncAll();
        $this->assertSame(6, $this->cap(IntegrationExecuteJob::groupKey($this->workspace)));

        $this->assertSame(2, (new RuntimeKeyCapsSync($caps))->run());
        $queue->setKeyCap(IntegrationExecuteJob::concurrencyKey($connection), null);
        $this->assertNull($this->cap(IntegrationExecuteJob::concurrencyKey($connection)));
    }

    /**
     * The job of a call carries the workspace as its group key, next to the connection's key.
     *
     * @return void
     */
    public function testJobCarriesTheWorkspaceGroupKey()
    {
        $request = new ExecuteRequest('c-1', 'get_item', [], 'k', 'step-1');
        $job = IntegrationExecuteJob::newJob($request, ['workspaceId' => 'w-1']);
        $this->assertSame('connection:c-1', $job->concurrencyKey());
        $this->assertSame('workspace:w-1', $job->groupKey());
        $this->assertNull(IntegrationExecuteJob::newJob($request)->groupKey());
    }

    /**
     * @param string $key
     * @return int|null
     */
    private function cap(string $key): ?int
    {
        $cap = $this->db->fetchColumn('SELECT cap FROM runtime_keys WHERE "key" = ?', [$key]);

        return $cap === false || $cap === null ? null : (int) $cap;
    }

    /**
     * @return string A new connection id, cleaned up afterwards
     */
    private function connection(): string
    {
        return $this->ids[] = create_guid();
    }

    /**
     * @param PostgresJobQueue $queue
     * @param string           $connection
     * @return void
     */
    private function enqueue(PostgresJobQueue $queue, string $connection): void
    {
        $this->db->begin();
        $queue->enqueue(IntegrationExecuteJob::newJob(
            new ExecuteRequest($connection, 'get_item', [], create_guid()),
            ['workspaceId' => $this->workspace]
        ));
        $this->db->commit();
    }

    /**
     * @return PostgresJobQueue
     */
    private function queue(): PostgresJobQueue
    {
        $config = new RuntimeConfig();

        return new PostgresJobQueue($this->db, $config, new JobFailurePolicy($config));
    }

    /**
     * @param PostgresJobQueue     $queue
     * @param array<string, int>   $connectionLimits connection id => connection.concurrency override
     * @param array<string, int>   $workspaceLimits workspace id => workspace.externalConcurrency override
     * @param string[]             $openCircuits the connections whose circuit is open
     * @return RuntimeKeyCaps
     */
    private function caps(PostgresJobQueue $queue, array $connectionLimits, array $workspaceLimits, array $openCircuits = []): RuntimeKeyCaps
    {
        $ids = $this->ids;
        $workspace = $this->workspace;
        $scopes = new class ($ids, $workspace, $connectionLimits, $workspaceLimits) extends RecordLimitScopes {
            private $ids;
            private $workspace;
            private $connectionLimits;
            private $workspaceLimits;

            public function __construct($ids, $workspace, $connectionLimits, $workspaceLimits)
            {
                $this->ids = $ids;
                $this->workspace = $workspace;
                $this->connectionLimits = $connectionLimits;
                $this->workspaceLimits = $workspaceLimits;
            }

            public function scopes(string $layer, array $ids): array
            {
                $scopes = [];
                foreach ($ids as $id) {
                    $scopes[$id] = $layer === LimitDefinition::LAYER_CONNECTION
                        ? LimitScope::system()->withConnection(
                            isset($this->connectionLimits[$id]) ? ['connection.concurrency' => $this->connectionLimits[$id]] : []
                        )
                        : LimitScope::system()->withWorkspace(
                            isset($this->workspaceLimits[$id]) ? ['workspace.externalConcurrency' => $this->workspaceLimits[$id]] : []
                        );
                }

                return $scopes;
            }
        };
        $caps = new class ($queue, new LimitResolver(LimitCatalog::fromConfig(), new FakeSystemLimitValues([])), $scopes, $ids, $workspace, $openCircuits) extends RuntimeKeyCaps {
            private $knownIds;
            private $knownWorkspace;
            private $knownOpen;

            public function __construct($queue, $resolver, $scopes, $ids, $workspace, $openCircuits)
            {
                $this->knownOpen = $openCircuits;
                parent::__construct($queue, $resolver, $scopes);
                $this->knownIds = $ids;
                $this->knownWorkspace = $workspace;
            }

            protected function ids(string $modelClass): array
            {
                return $modelClass === \Gaia\MVC\Models\Workspace::class ? [$this->knownWorkspace] : $this->knownIds;
            }

            protected function openCircuits(array $ids): array
            {
                return array_values(array_intersect($ids, $this->knownOpen));
            }
        };

        return $caps;
    }
}
