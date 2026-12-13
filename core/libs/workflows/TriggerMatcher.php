<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Finds the trigger nodes an event starts: the trigger nodes of the event's
 * kind in Active workflows whose scope covers the event's project. Used by the
 * inline TriggerDispatcher and by the runtime's outbox dispatcher.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TriggerMatcher
{
    /**
     * @var ActiveTriggerNodes
     */
    private $nodes;

    /**
     * @param ActiveTriggerNodes|null $nodes
     */
    public function __construct(?ActiveTriggerNodes $nodes = null)
    {
        $this->nodes = $nodes ?: new ActiveTriggerNodes();
    }

    /**
     * The trigger nodes the event starts.
     *
     * @param  string      $eventName
     * @param  string|null $projectId The event's project; null for an event outside any project.
     * @return array[] Each workflowId, nodeId, config and scope (see ActiveTriggerNodes::ofKind).
     */
    public function matches($eventName, $projectId)
    {
        $matches = [];
        foreach ($this->nodes->ofKind($eventName) as $node) {
            if (WorkflowScope::covers($node['scope'], $projectId)) {
                $matches[] = $node;
            }
        }

        return $matches;
    }
}
