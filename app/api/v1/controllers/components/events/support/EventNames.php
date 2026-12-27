<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events\Support;

use Gaia\Libraries\Events\EventRegistry;

/**
 * This class holds the names of the Hermes domain events, so code refers to
 * them by constant. Which of them Gaia sends is the event registry's call
 * (app/metadata/events.php, live-updates D-013): the enabled events on the
 * hermes channel. Keep the names in lockstep with
 * hermes/src/contract/names.js EVENT_ALLOWLIST.
 *
 * @class   EventNames
 * @package Gaia\MVC\REST\Controllers\Components\Events\Support
 */
class EventNames
{
    /**
     * Issue status or milestone lane changed.
     *
     * @var string
     */
    const ISSUE_STATUS_CHANGED = 'issue.status.changed';

    /**
     * Issue assignee changed.
     *
     * @var string
     */
    const ISSUE_ASSIGNEE_CHANGED = 'issue.assignee.changed';

    /**
     * Milestone created.
     *
     * @var string
     */
    const MILESTONE_CREATED = 'milestone.created';

    /**
     * Milestone status transitioned to completed.
     *
     * @var string
     */
    const MILESTONE_COMPLETED = 'milestone.completed';

    /**
     * Issue created.
     *
     * @var string
     */
    const ISSUE_CREATED = 'issue.created';

    /**
     * Issue start or end date changed.
     *
     * @var string
     */
    const ISSUE_DATES_CHANGED = 'issue.dates.changed';

    /**
     * Issue parent/dependency created.
     *
     * @var string
     */
    const ISSUE_DEPENDENCY_CREATED = 'issue.dependency.created';

    /**
     * Issue parent/dependency removed.
     *
     * @var string
     */
    const ISSUE_DEPENDENCY_DELETED = 'issue.dependency.deleted';

    /**
     * Conversation-room comment created.
     *
     * @var string
     */
    const CONVERSATION_COMMENT_CREATED = 'conversation.comment.created';

    /**
     * Conversation-room comment updated.
     *
     * @var string
     */
    const CONVERSATION_COMMENT_UPDATED = 'conversation.comment.updated';

    /**
     * Conversation-room comment deleted.
     *
     * @var string
     */
    const CONVERSATION_COMMENT_DELETED = 'conversation.comment.deleted';

    /**
     * Conversation-room vote added.
     *
     * @var string
     */
    const CONVERSATION_VOTE_ADDED = 'conversation.vote.added';

    /**
     * Conversation-room vote removed.
     *
     * @var string
     */
    const CONVERSATION_VOTE_REMOVED = 'conversation.vote.removed';

    /**
     * Conversation room created.
     *
     * @var string
     */
    const CONVERSATION_CREATED = 'conversation.created';

    /**
     * Chat room (direct or group thread) created, or a person added to a
     * group. Scoped to user:<userId> of each participant (the new one only
     * when a person is added), never to the project.
     *
     * @var string
     */
    const CHATROOM_CREATED = 'chatroom.created';

    /**
     * Chat room changed (group name or linked issue). Scoped to each
     * participant's user:<userId>.
     *
     * @var string
     */
    const CHATROOM_UPDATED = 'chatroom.updated';

    /**
     * Chat-room comment created. Scoped to each participant's user:<userId>.
     *
     * @var string
     */
    const CHATROOM_COMMENT_CREATED = 'chatroom.comment.created';

    /**
     * Chat-room comment updated. Scoped to each participant's user:<userId>.
     *
     * @var string
     */
    const CHATROOM_COMMENT_UPDATED = 'chatroom.comment.updated';

    /**
     * Chat-room comment deleted. Scoped to each participant's user:<userId>.
     *
     * @var string
     */
    const CHATROOM_COMMENT_DELETED = 'chatroom.comment.deleted';

    /**
     * System notification created for a recipient.
     *
     * @var string
     */
    const NOTIFICATION_CREATED = 'notification.created';

    /**
     * Idea created.
     *
     * @var string
     */
    const IDEA_CREATED = 'idea.created';

    /**
     * Idea title, description or status changed.
     *
     * @var string
     */
    const IDEA_UPDATED = 'idea.updated';

    /**
     * Idea message created.
     *
     * @var string
     */
    const IDEA_MESSAGE_CREATED = 'idea.message.created';

    /**
     * Idea plan created.
     *
     * @var string
     */
    const IDEA_PLAN_CREATED = 'idea.plan.created';

    /**
     * Idea plan status or error changed.
     *
     * @var string
     */
    const IDEA_PLAN_STATUS_CHANGED = 'idea.plan.status.changed';

    /**
     * Idea plan issue created.
     *
     * @var string
     */
    const IDEA_PLANISSUE_CREATED = 'idea.planissue.created';

    /**
     * A workflow's 'Run agent' step waits for the agent's runtime. Scoped to
     * user:<agentUserId>; carries ids only (hermes D-017).
     *
     * @var string
     */
    const WORKFLOW_AGENT_RUN_REQUESTED = 'workflow.agent.run.requested';

    /**
     * A blocked issue is due for its timed retry (Agent runtime D-004). Scoped to
     * user:<agentUserId>, and also runtimes for a delegable agent; carries ids only.
     *
     * @var string
     */
    const AGENT_RETRY_REQUESTED = 'agent.retry.requested';

    /**
     * The worker started a workflow run an event triggered. Scoped to the
     * run's project; carries ids only.
     *
     * @var string
     */
    const WORKFLOW_RUN_STARTED = 'workflow.run.started';

    /**
     * A workflow run completed or failed. Scoped to the run's project; carries
     * ids only, no error text.
     *
     * @var string
     */
    const WORKFLOW_RUN_FINISHED = 'workflow.run.finished';

    /**
     * A user's access changed: account status, a deactivation's session
     * revocation, or a membership created or deleted. Scoped to
     * user:<userId>; carries the user id only (hermes D-009).
     *
     * @var string
     */
    const USER_ACCESS_CHANGED = 'user.access.changed';

    /**
     * A user was mentioned in a record's text.
     *
     * @var string
     */
    const USER_MENTIONED = 'user.mentioned';

    /**
     * Doc created.
     *
     * @var string
     */
    const DOC_CREATED = 'doc.created';

    /**
     * Doc updated.
     *
     * @var string
     */
    const DOC_UPDATED = 'doc.updated';

    /**
     * Doc deleted.
     *
     * @var string
     */
    const DOC_DELETED = 'doc.deleted';

    /**
     * A searchable record's semantic text changed, so Ares re-embeds it.
     * Scoped to service:ares; carries the search type, the resource and the
     * record id only.
     *
     * @var string
     */
    const SEARCH_SEMANTIC_CHANGED = 'search.semantic.changed';

    /**
     * The names HermesPublisher may post: the registry's enabled events on
     * the hermes channel.
     *
     * @method allowed
     * @return string[]
     */
    public static function allowed()
    {
        return (new EventRegistry())->names(EventRegistry::CHANNEL_HERMES);
    }

    /**
     * Returns true when the registry enables the event on the hermes channel.
     *
     * @param  string $eventName The domain-event name to check.
     * @method isAllowed
     * @return bool
     */
    public static function isAllowed($eventName)
    {
        return (new EventRegistry())->publishes($eventName, EventRegistry::CHANNEL_HERMES);
    }
}
