<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\Libraries\Workflows\WorkflowSnapshot;
use PHPUnit\Framework\TestCase;

/**
 * WorkflowSnapshot (shape, JSON and hash) and WorkflowPublisher's plan: a draft that does not run or equals the
 * latest version is refused, a changed one becomes the next number with the exact graph.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowPublisherTest extends TestCase
{
    public function testTheSnapshotHasTheContractShapeOrderedById()
    {
        $snapshots = new WorkflowSnapshot();
        list($nodes, $edges) = $this->graph();

        $snapshot = $snapshots->build(array_reverse($nodes), $edges);

        $this->assertSame([
            'nodes' => [
                ['id' => 'end', 'category' => 'action', 'kind' => 'end', 'name' => 'End', 'config' => [],
                    'positionX' => null, 'positionY' => null],
                ['id' => 't', 'category' => 'trigger', 'kind' => 'issue.created', 'name' => 'Start',
                    'config' => ['b' => 1, 'a' => ['x' => 1]], 'positionX' => 5, 'positionY' => 6],
            ],
            'edges' => [['id' => 'e', 'fromNodeId' => 't', 'fromPort' => 'next', 'toNodeId' => 'end']],
        ], $snapshot);
        $this->assertSame(
            '{"nodes":[{"id":"end","category":"action","kind":"end","name":"End","config":{},"positionX":null,'
            . '"positionY":null},{"id":"t","category":"trigger","kind":"issue.created","name":"Start","config":'
            . '{"b":1,"a":{"x":1}},"positionX":5,"positionY":6}],"edges":[{"id":"e","fromNodeId":"t","fromPort":'
            . '"next","toNodeId":"end"}]}',
            $snapshots->encode($snapshot)
        );
    }

    public function testTheHashIgnoresOrderAndPositionsButNotContent()
    {
        $snapshots = new WorkflowSnapshot();
        list($nodes, $edges) = $this->graph();
        $hash = $snapshots->hash($snapshots->build($nodes, $edges));

        $reordered = $nodes;
        $reordered[0]['config'] = ['a' => ['x' => 1], 'b' => 1];
        $this->assertSame($hash, $snapshots->hash($snapshots->build(array_reverse($reordered), $edges)));

        $moved = $nodes;
        $moved[0]['positionX'] = 50;
        $this->assertSame($hash, $snapshots->hash($snapshots->build($moved, $edges)));

        $changed = $nodes;
        $changed[0]['config']['b'] = 2;
        $this->assertNotSame($hash, $snapshots->hash($snapshots->build($changed, $edges)));
        $this->assertSame(64, strlen($hash));
    }

    public function testTheFirstPublishIsVersionOne()
    {
        $plan = $this->publisher(null)->plan('wf-1');

        $this->assertTrue($plan->isChange());
        $this->assertSame(1, $plan->number());
        $this->assertSame([], $plan->refusals());
    }

    public function testPublishingWithoutChangesIsRefused()
    {
        list($nodes, $edges) = $this->graph();
        $snapshots = new WorkflowSnapshot();
        $latest = ['id' => 'v-4', 'number' => 4, 'graphHash' => $snapshots->hash($snapshots->build($nodes, $edges))];

        $plan = $this->publisher($latest)->plan('wf-1');

        $this->assertFalse($plan->isChange());
        $this->assertSame(4, $plan->number());
        $this->assertSame(['No changes since version 4.'], $plan->refusals());
    }

    public function testPublishingAChangeIsTheNextNumberWithTheExactGraph()
    {
        $publisher = $this->publisher(['id' => 'v-4', 'number' => 4, 'graphHash' => 'old']);
        $plan = $publisher->plan('wf-1');
        $version = new \stdClass();

        $publisher->stamp($version, $plan, 'user-1');

        $this->assertSame(5, $version->number);
        $snapshots = new WorkflowSnapshot();
        list($nodes, $edges) = $this->graph();
        $this->assertSame($snapshots->encode($snapshots->build($nodes, $edges)), $version->graph);
        $this->assertSame($plan->hash(), $version->graphHash);
        $this->assertSame('user-1', $version->publishedBy);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $version->publishedAt);
    }

    public function testANewNumberIsAboveTheWorkflowsCurrentCount()
    {
        $plan = $this->publisher(null, 7)->plan('wf-1');

        $this->assertSame(8, $plan->number());
    }

    public function testADraftThatDoesNotRunIsRefused()
    {
        $publisher = $this->publisher(null, 0, [['id' => 'end', 'name' => 'End', 'category' => 'action', 'kind' => 'end', 'config' => []]], []);

        $this->assertSame('A workflow needs exactly one trigger; it has 0.', $publisher->plan('wf-1')->refusals()[0]);
    }

    /**
     * @return array [nodes, edges] of a valid graph
     */
    private function graph(): array
    {
        return [
            [
                ['id' => 't', 'name' => 'Start', 'category' => 'trigger', 'kind' => 'issue.created',
                    'config' => ['b' => 1, 'a' => ['x' => 1]], 'positionX' => 5, 'positionY' => 6],
                ['id' => 'end', 'name' => 'End', 'category' => 'action', 'kind' => 'end', 'config' => []],
            ],
            [['id' => 'e', 'fromNodeId' => 't', 'fromPort' => 'next', 'toNodeId' => 'end']],
        ];
    }

    /**
     * @param  array|null $latest
     * @param  int        $current
     * @param  array|null $nodes  null for the valid graph
     * @param  array      $edges
     * @return WorkflowPublisher
     */
    private function publisher(?array $latest, int $current = 0, ?array $nodes = null, array $edges = []): WorkflowPublisher
    {
        if ($nodes === null) {
            list($nodes, $edges) = $this->graph();
        }

        return new class ($latest, $current, $nodes, $edges) extends WorkflowPublisher {
            private $latestRow;
            private $current;
            private $nodes;
            private $edges;

            public function __construct(?array $latest, int $current, array $nodes, array $edges)
            {
                parent::__construct();
                $this->latestRow = $latest;
                $this->current = $current;
                $this->nodes = $nodes;
                $this->edges = $edges;
            }

            protected function lock(string $workflowId): void
            {
            }

            protected function draft(string $workflowId): array
            {
                return [$this->nodes, $this->edges];
            }

            protected function latest(string $workflowId): ?array
            {
                return $this->latestRow;
            }

            protected function currentVersion(string $workflowId): int
            {
                return $this->current;
            }
        };
    }
}
