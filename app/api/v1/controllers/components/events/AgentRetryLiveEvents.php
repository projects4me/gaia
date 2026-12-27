<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Agents\Blocks\AgentRetryRequests;
use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Gaia\MVC\REST\Controllers\Components\Events\Support\HermesPublisher;

/**
 * Publishes agent.retry.requested (Agent runtime D-004) to the agent's own user scope (user:<agentUserId>), and also
 * to the `runtimes` scope for a delegable agent, as workflow.agent.run.requested is (live-updates D-010, D-012; hermes
 * ah-5884). The event carries ids only: resource the agent block, meta {blockId, issueId, agentId, attempt}. Both
 * scopes go out before a failure throws.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components\Events
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentRetryLiveEvents implements AgentRetryRequests
{
    /**
     * @var HermesPublisher
     */
    protected $publisher;

    /**
     * @param HermesPublisher|null $publisher
     */
    public function __construct($publisher = null)
    {
        $this->publisher = $publisher ?: new HermesPublisher();
    }

    /**
     * {@inheritdoc}
     */
    public function retryRequested(array $retry): void
    {
        if (empty($retry['agentUserId']) || empty($retry['blockId'])) {
            return;
        }
        $scopes = ['user:' . (string) $retry['agentUserId']];
        if (!empty($retry['delegable'])) {
            $scopes[] = AgentRunLiveEvents::RUNTIMES_SCOPE;
        }
        $failed = [];
        foreach ($scopes as $scope) {
            if (!$this->publish($scope, $retry)) {
                $failed[] = $scope;
            }
        }
        if ($failed) {
            throw new \RuntimeException('Hermes did not take the agent retry request for scope ' . implode(', ', $failed) . '.');
        }
    }

    /**
     * @param  string $scope
     * @param  array  $retry
     * @return bool Whether Hermes took the event.
     */
    private function publish($scope, array $retry)
    {
        $envelope = $this->publisher->publishDomainEvent(
            EventNames::AGENT_RETRY_REQUESTED,
            $scope,
            'agentblock',
            (string) $retry['blockId'],
            [],
            [
                'blockId' => (string) $retry['blockId'],
                'issueId' => (string) ($retry['issueId'] ?? ''),
                'agentId' => (string) ($retry['agentId'] ?? ''),
                'attempt' => (int) ($retry['attempt'] ?? 0),
            ]
        );

        return $envelope === null || $this->publisher->wasDelivered();
    }
}
