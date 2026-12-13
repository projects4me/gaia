<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Starts the workflows a domain event triggers inline, in the request that
 * raised it (the nodes come from TriggerMatcher). The runtime's outbox
 * dispatcher replaces this path at rt-cutover.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TriggerDispatcher
{
    /**
     * @var TriggerMatcher
     */
    private $matcher;

    /**
     * @var WorkflowEngine
     */
    private $engine;

    /**
     * @param ActiveTriggerNodes|null $nodes
     * @param WorkflowEngine|null     $engine
     */
    public function __construct(?ActiveTriggerNodes $nodes = null, ?WorkflowEngine $engine = null)
    {
        $this->matcher = new TriggerMatcher($nodes);
        $this->engine = $engine ?: new WorkflowRunner();
    }

    /**
     * Starts each workflow the event triggers.
     *
     * @param  array $payload The trigger payload (see TriggerPayload).
     * @return int The number of runs started.
     */
    public function dispatch(array $payload)
    {
        $projectId = isset($payload['projectId']) ? $payload['projectId'] : null;
        $started = 0;
        foreach ($this->matcher->matches($payload['eventName'], $projectId) as $node) {
            $this->engine->start($node['workflowId'], $node['nodeId'], $payload);
            $started++;
        }

        return $started;
    }
}
