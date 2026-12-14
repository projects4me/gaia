<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Checks that a workflow's parallel branches come back together only at joins, and that a join joins branches of one
 * parallel split (Process Platform — Workflow and BPM engine §3.2): a join waiting on branches of different splits,
 * or on one branch twice, could wait forever, and a node reached from two branches without a join would run once per
 * branch.
 *
 * Each node gets the branches it lies on, innermost last: a split's target lies on the split's branches plus its own
 * branch (split and target), a join's node on the branches its inputs share, any other node on the branches of the
 * node before it. A node other than a join must lie on the same branches by every edge into it; every input of a
 * join must lie on a different branch of the same split, inside the same outer branches. The graph has no cycle
 * (WorkflowGraph checks that first).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParallelBranches
{
    /**
     * The problems with the graph's parallel branches, empty when there are none.
     *
     * @param  array    $byId  Nodes by id: category, kind.
     * @param  array    $edges fromNodeId, toNodeId.
     * @param  callable $label fn(array $node): string, how a node is named in an error.
     * @return string[]
     */
    public function errors(array $byId, array $edges, callable $label)
    {
        $into = [];
        $out = [];
        $pending = array_fill_keys(array_keys($byId), 0);
        foreach ($edges as $edge) {
            if (!isset($byId[$edge['fromNodeId']], $byId[$edge['toNodeId']])) {
                continue;
            }
            $out[$edge['fromNodeId']][] = $edge['toNodeId'];
            $pending[$edge['toNodeId']]++;
        }

        $branches = [];
        $errors = [];
        $ready = array_keys(array_filter($pending, function ($count) {
            return $count === 0;
        }));
        while ($ready !== []) {
            $id = array_shift($ready);
            $node = $byId[$id];
            if ($node['category'] === NodeKindCatalog::TRIGGER) {
                $branches[$id] = [];
            } elseif (isset($into[$id])) {
                list($branches[$id], $error) = NodeKindCatalog::joins($node['category'], $node['kind'])
                    ? $this->joined($into[$id])
                    : $this->merged($into[$id]);
                if ($error !== null) {
                    $errors[] = sprintf($error, $label($node));
                }
            }
            foreach (isset($out[$id]) ? $out[$id] : [] as $to) {
                if (array_key_exists($id, $branches)) {
                    $into[$to][] = NodeKindCatalog::fansOut($node['category'], $node['kind'])
                        ? array_merge($branches[$id], [$id . '>' . $to])
                        : $branches[$id];
                }
                if (--$pending[$to] === 0) {
                    $ready[] = $to;
                }
            }
        }

        return $errors;
    }

    /**
     * The branches a node other than a join lies on, from the branches of its inputs.
     *
     * @param  array[] $inputs The branches of each edge into the node.
     * @return array [branches, error format (%s the node) or null]
     */
    private function merged(array $inputs)
    {
        foreach ($inputs as $input) {
            if ($input !== $inputs[0]) {
                return [$inputs[0], '%s is reached from parallel branches; bring them together with a join first.'];
            }
        }

        return [$inputs[0], null];
    }

    /**
     * The branches a join's node lies on: those its inputs share, outside the split they come from.
     *
     * @param  array[] $inputs The branches of each edge into the join.
     * @return array [branches, error format (%s the join) or null]
     */
    private function joined(array $inputs)
    {
        $refused = '%s must join different branches of one parallel split.';
        $outer = array_slice($inputs[0], 0, -1);
        $split = null;
        $seen = [];
        foreach ($inputs as $input) {
            if ($input === [] || array_slice($input, 0, -1) !== $outer) {
                return [$outer, $refused];
            }
            $branch = end($input);
            $from = substr($branch, 0, strrpos($branch, '>'));
            if (($split !== null && $from !== $split) || isset($seen[$branch])) {
                return [$outer, $refused];
            }
            $split = $from;
            $seen[$branch] = true;
        }

        return [$outer, null];
    }
}
