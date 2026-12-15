<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The compensation paths of a workflow (Workflows D-009; Process Platform — Workflow and BPM engine §4.3, the saga
 * pattern): an action other than end may have an edge from its optional `compensate` port to a compensation path, the
 * undo of what the action did, which the engine runs (RunCompensation) when the run fails later with no error port to
 * catch the failure.
 *
 * A compensation path is the nodes reached from a `compensate` edge. Its checks before a workflow is published:
 * - it holds only actions (a chain of actions ending at end): no trigger, condition, wait (actor, timer) or flow node;
 * - its nodes have no edge from an error port or from `compensate`;
 * - it is reached only from its `compensate` edge: every edge into one of its nodes comes from the `compensate` edge
 *   or from another of its nodes, and the node a `compensate` edge leads to has no other edge into it, so the engine
 *   finds the step a compensation undoes from the path's first node.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CompensationPaths
{
    /**
     * The optional port that leads from an action to its compensation path.
     */
    public const PORT = 'compensate';

    /**
     * Whether a node of this kind may have a compensation path: an action other than end.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function canCompensate($category, $kind)
    {
        // A transform step changes nothing outside its run, so there is nothing to undo (Workflows D-019).
        return $category === NodeKindCatalog::ACTION && $kind !== NodeKindCatalog::END
            && !TransformStep::is($category, $kind);
    }

    /**
     * The problems with the graph's compensation paths, empty when there are none.
     *
     * @param  array    $byId  Nodes by id: category, kind.
     * @param  array    $edges fromNodeId, fromPort, toNodeId.
     * @param  callable $label fn(array $node): string, how a node is named in an error.
     * @return string[]
     */
    public function errors(array $byId, array $edges, callable $label)
    {
        $starts = [];
        $out = [];
        $into = [];
        foreach ($edges as $edge) {
            if ($edge['fromPort'] === self::PORT) {
                $starts[$edge['toNodeId']] = true;
            }
            $out[$edge['fromNodeId']][] = $edge;
            $into[$edge['toNodeId']][] = $edge;
        }
        $onPath = $this->reached(array_keys($starts), $out);

        $errors = [];
        foreach (array_keys($onPath) as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $name = $label($byId[$id]);
            if ($byId[$id]['category'] !== NodeKindCatalog::ACTION) {
                $errors[] = "{$name} is on a compensation path, which may hold only actions.";
            }
            foreach (isset($out[$id]) ? $out[$id] : [] as $edge) {
                if ($edge['fromPort'] === self::PORT || in_array($edge['fromPort'], ErrorPorts::all(), true)) {
                    $errors[] = "{$name} is on a compensation path, which cannot have error or compensate ports.";
                    break;
                }
            }
            $incoming = isset($into[$id]) ? $into[$id] : [];
            foreach ($incoming as $edge) {
                if ($edge['fromPort'] !== self::PORT && !isset($onPath[$edge['fromNodeId']])) {
                    $errors[] = "{$name} is on a compensation path, which may be reached only from its compensate port.";
                    break;
                }
            }
            if (isset($starts[$id]) && count($incoming) > 1) {
                $errors[] = "{$name} starts a compensation path, so no other edge may lead into it.";
            }
        }

        return $errors;
    }

    /**
     * The nodes reached from the starts, the starts included.
     *
     * @param  string[] $starts
     * @param  array    $out    Edges by the node they leave.
     * @return array Node ids as keys.
     */
    private function reached(array $starts, array $out)
    {
        $seen = [];
        $pending = $starts;
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach (isset($out[$id]) ? $out[$id] : [] as $edge) {
                $pending[] = $edge['toNodeId'];
            }
        }

        return $seen;
    }
}
