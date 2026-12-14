<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * Turns an outbox row's origin (type, id, chain of run ids, depth; see
 * EventOrigin) into what LoopGuard reads from a payload: the run that caused
 * the event, the runs that led to it (the first is the chain's root), the
 * workflow of each of those runs and its depth.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OriginRunChain
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @param AdapterInterface $db
     */
    public function __construct(AdapterInterface $db)
    {
        $this->db = $db;
    }

    /**
     * The LoopGuard::KEY entry for an event of the origin.
     *
     * @param  array $origin The stored origin: type, id, chain, depth.
     * @return array id, chain (the run ids, oldest first), workflowIds (one per run in the chain) and depth; empty
     *               when no run led to the event.
     */
    public function carried(array $origin)
    {
        $runIds = isset($origin['chain']) && is_array($origin['chain']) ? array_map('strval', $origin['chain']) : [];
        $byRun = isset($origin['type'], $origin['id']) && $origin['type'] === 'run' && (string) $origin['id'] !== '';
        if ($byRun) {
            $runIds[] = (string) $origin['id'];
        }
        $runIds = array_values(array_unique(array_filter($runIds, 'strlen')));
        $depth = isset($origin['depth']) ? max(0, (int) $origin['depth']) : 0;
        if ($runIds === [] && $depth === 0) {
            return [];
        }

        return [
            'id' => $byRun ? (string) $origin['id'] : ($runIds === [] ? null : end($runIds)),
            'chain' => $runIds,
            'workflowIds' => $this->workflowIds($runIds),
            'depth' => $depth,
        ];
    }

    /**
     * The workflow of each run, so a workflow with two runs in the chain is listed twice.
     *
     * @param  string[] $runIds
     * @return string[]
     */
    private function workflowIds(array $runIds)
    {
        if ($runIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT "workflowId" FROM workflow_runs WHERE id IN ('
            . implode(', ', array_fill(0, count($runIds), '?')) . ')',
            Enum::FETCH_ASSOC,
            $runIds
        );

        return array_values(array_map('strval', array_column($rows, 'workflowId')));
    }
}
