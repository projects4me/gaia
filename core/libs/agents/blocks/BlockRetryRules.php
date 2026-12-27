<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * Who is expected to act on a blocked issue, and the status an escalated issue moves to (Agent runtime D-004;
 * `agentBlocks.retry` in config/agentblocks.php). A person is expected to act while the issue's status is one of the
 * waiting statuses (compared without case) or the issue is not assigned to the agent's user; then the block is not
 * retried.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryRules
{
    /**
     * @var string[] lower case
     */
    private array $waitingStatuses;

    private string $escalationStatus;

    /**
     * @param string[] $waitingStatuses
     * @param string   $escalationStatus
     */
    public function __construct(array $waitingStatuses, string $escalationStatus)
    {
        $this->waitingStatuses = array_map(function ($status) {
            return strtolower(trim((string) $status));
        }, $waitingStatuses);
        $this->escalationStatus = $escalationStatus;
    }

    /**
     * The rules of config/agentblocks.php; feedback and pending wait, and escalation moves to feedback, when unset.
     *
     * @return self
     */
    public static function fromConfig(): self
    {
        $di = \Phalcon\Di\Di::getDefault();
        $blocks = $di !== null && $di->has('config') ? $di->get('config')->get('agentBlocks') : null;
        $retry = $blocks !== null ? $blocks->get('retry') : null;
        $retry = is_object($retry) && method_exists($retry, 'toArray') ? $retry->toArray() : (array) $retry;
        $waiting = $retry['waitingStatuses'] ?? ['feedback', 'pending'];

        return new self(is_array($waiting) ? $waiting : [], (string) ($retry['escalationStatus'] ?? 'feedback'));
    }

    /**
     * Whether a person is expected to act on the issue, so the agent's block waits for them.
     *
     * @param  string|null $issueStatus   The issue's status name.
     * @param  string|null $issueAssignee The issue's assignee (a user id).
     * @param  string      $agentUserId   The agent's user.
     * @return bool
     */
    public function personExpected(?string $issueStatus, ?string $issueAssignee, string $agentUserId): bool
    {
        if (in_array(strtolower(trim((string) $issueStatus)), $this->waitingStatuses, true)) {
            return true;
        }

        return $agentUserId === '' || (string) $issueAssignee !== $agentUserId;
    }

    /**
     * @return string The issue status (id or name) an escalated issue moves to.
     */
    public function escalationStatus(): string
    {
        return $this->escalationStatus;
    }
}
