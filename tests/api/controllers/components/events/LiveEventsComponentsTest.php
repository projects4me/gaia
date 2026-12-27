<?php

namespace Gaia\Tests\Controller\Components\Events;

use PHPUnit\Framework\TestCase;
use Phalcon\Events\Event;
use Gaia\MVC\REST\Controllers\Components\Events\IssueLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\MilestoneLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ConversationCommentLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ConversationVoteLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ConversationLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ChatroomLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ChatroomCommentLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\ConverserLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRunLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRetryLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowRunLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\NotificationLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\MentionLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\SearchLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\DocLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\IdeaLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\IdeamessageLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\IdeaplanLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\IdeaplanissueLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\UserAccessLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\MembershipLiveEventsComponent;
use Gaia\MVC\REST\Controllers\Components\Events\UserroleLiveEventsComponent;
use Gaia\Libraries\Events\EventRegistry;
use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Gaia\MVC\REST\Controllers\Components\Events\Support\HermesPublisher;
use Gaia\MVC\REST\Controllers\Components\Events\Support\ProjectIdResolver;

/**
 * Unit tests for selective Hermes live-event components.
 */
class LiveEventsComponentsTest extends TestCase
{
    public function testIssueCreatePublishesAllowlistedFields()
    {
        $posted = array();
        $component = $this->make(IssueLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterCreate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'subject' => 'New issue',
            'status' => 'new',
            'assignee' => 'user-1',
            'audit' => array(),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('issue.created', $posted[0]['eventName']);
        $this->assertEquals('New issue', $posted[0]['changes']['subject']);
        $this->assertArrayNotHasKey('audit', $posted[0]['changes']);
    }

    public function testMultiFieldIssuePatchPublishesEachMatchingEvent()
    {
        $posted = array();
        $component = $this->make(IssueLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'issueNumber' => 12,
            'audit' => array(
                'status' => array('old' => 'new', 'new' => 'in_progress'),
                'assignee' => array('old' => 'user-1', 'new' => 'user-2'),
                'startDate' => array('old' => '2026-01-01', 'new' => '2026-01-02'),
                'parentId' => array('old' => null, 'new' => 'issue-2'),
            ),
        ));

        $this->assertEquals(array(
            'issue.status.changed',
            'issue.assignee.changed',
            'issue.dates.changed',
            'issue.dependency.created',
        ), array_column($posted, 'eventName'));
    }

    public function testDependencyReplacementPublishesDeleteThenCreate()
    {
        $posted = array();
        $component = $this->make(IssueLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'audit' => array(
                'parentId' => array('old' => 'issue-a', 'new' => 'issue-b'),
            ),
        ));

        $this->assertEquals('issue.dependency.deleted', $posted[0]['eventName']);
        $this->assertNull($posted[0]['changes']['parentId']);
        $this->assertEquals('issue-a', $posted[0]['meta']['predecessorIssueId']);
        $this->assertEquals('issue.dependency.created', $posted[1]['eventName']);
        $this->assertEquals('issue-b', $posted[1]['changes']['parentId']);
    }

    public function testDependencyDeleteUsesOldParent()
    {
        $posted = array();
        $component = $this->make(IssueLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'audit' => array(
                'parentId' => array('old' => 'issue-a', 'new' => null),
            ),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('issue.dependency.deleted', $posted[0]['eventName']);
        $this->assertEquals('issue-a', $posted[0]['meta']['predecessorIssueId']);
    }

    public function testNoOpIssueUpdatePublishesNothing()
    {
        $posted = array();
        $component = $this->make(IssueLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'audit' => array(),
        ));
        $this->assertSame(array(), $posted);
    }

    public function testMilestoneCompletedRequiresTransitionIntoCompleted()
    {
        $completed = array();
        $this->fire($this->make(MilestoneLiveEventsComponent::class, $completed), 'afterUpdate', (object) array(
            'id' => 'm1',
            'projectId' => 'project-1',
            'audit' => array(
                'status' => array('old' => 'in_progress', 'new' => 'completed'),
            ),
        ));
        $this->assertEquals('milestone.completed', $completed[0]['eventName']);

        $alreadyCompleted = array();
        $this->fire($this->make(MilestoneLiveEventsComponent::class, $alreadyCompleted), 'afterUpdate', (object) array(
            'id' => 'm1',
            'projectId' => 'project-1',
            'audit' => array(
                'status' => array('old' => 'completed', 'new' => 'completed'),
            ),
        ));
        $this->assertSame(array(), $alreadyCompleted);

        $otherStatus = array();
        $this->fire($this->make(MilestoneLiveEventsComponent::class, $otherStatus), 'afterUpdate', (object) array(
            'id' => 'm1',
            'projectId' => 'project-1',
            'audit' => array(
                'status' => array('old' => 'planned', 'new' => 'in_progress'),
            ),
        ));
        $this->assertSame(array(), $otherStatus);
    }

    public function testCommentEventsIgnoreIssueComments()
    {
        $ignored = array();
        $this->fire($this->make(ConversationCommentLiveEventsComponent::class, $ignored), 'afterCreate', (object) array(
            'id' => 'c1',
            'relatedTo' => 'issue',
            'relatedId' => 'issue-1',
        ));
        $this->assertSame(array(), $ignored);

        $created = array();
        $this->fire($this->make(ConversationCommentLiveEventsComponent::class, $created), 'afterCreate', (object) array(
            'id' => 'c2',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'comment' => 'hello',
            'dateCreated' => '2026-08-28 12:34:56',
            'dateModified' => '2026-08-28 12:34:56',
        ));
        $this->assertEquals('conversation.comment.created', $created[0]['eventName']);
        $this->assertEquals('2026-08-28 12:34:56', $created[0]['changes']['dateCreated']);
        $this->assertEquals('2026-08-28 12:34:56', $created[0]['changes']['dateModified']);

        $deleted = array();
        $this->fire($this->make(ConversationCommentLiveEventsComponent::class, $deleted), 'afterDelete', (object) array(
            'id' => 'c2',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'comment' => 'hello',
        ));
        $this->assertEquals('conversation.comment.deleted', $deleted[0]['eventName']);
    }

    public function testCommentUpdatePublishesTheChangedFields()
    {
        $posted = array();
        $this->fire($this->make(ConversationCommentLiveEventsComponent::class, $posted), 'afterUpdate', (object) array(
            'id' => 'c2',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'audit' => array(
                'comment' => array('old' => 'hello', 'new' => 'hello again'),
            ),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('conversation.comment.updated', $posted[0]['eventName']);
        $this->assertEquals('c2', $posted[0]['resource']['id']);
        $this->assertEquals(array('comment' => 'hello again'), $posted[0]['changes']);
    }

    public function testVoteEventsIgnoreNonConversationVotes()
    {
        $ignored = array();
        $this->fire($this->make(ConversationVoteLiveEventsComponent::class, $ignored), 'afterCreate', (object) array(
            'id' => 'v1',
            'relatedTo' => 'wiki',
            'relatedId' => 'w1',
        ));
        $this->assertSame(array(), $ignored);

        $added = array();
        $this->fire($this->make(ConversationVoteLiveEventsComponent::class, $added), 'afterCreate', (object) array(
            'id' => 'v2',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'vote' => 1,
        ));
        $this->assertEquals('conversation.vote.added', $added[0]['eventName']);

        $removed = array();
        $this->fire($this->make(ConversationVoteLiveEventsComponent::class, $removed), 'afterDelete', (object) array(
            'id' => 'v2',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'vote' => 1,
        ));
        $this->assertEquals('conversation.vote.removed', $removed[0]['eventName']);
    }

    public function testConversationCreatedOnlyOnCreate()
    {
        $created = array();
        $component = $this->make(ConversationLiveEventsComponent::class, $created);
        $model = (object) array(
            'id' => 'room-1',
            'projectId' => 'project-1',
            'subject' => 'Thread',
        );
        $this->fire($component, 'afterCreate', $model);
        $this->assertEquals('conversation.created', $created[0]['eventName']);

        $updated = array();
        $this->fire($this->make(ConversationLiveEventsComponent::class, $updated), 'afterUpdate', $model);
        $this->assertSame(array(), $updated);
    }

    public function testComponentsPublishThroughTheirOwnHooks()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $resolver = $this->createStubResolver('project-1');

        $issue = new IssueLiveEventsComponent($publisher, $resolver);
        $this->fire($issue, 'afterUpdate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'audit' => array(
                'status' => array('old' => 'new', 'new' => 'done'),
            ),
        ));

        $milestone = new MilestoneLiveEventsComponent($publisher, $resolver);
        $this->fire($milestone, 'afterCreate', (object) array(
            'id' => 'm1',
            'projectId' => 'project-1',
            'name' => 'Sprint',
        ));

        $comment = new ConversationCommentLiveEventsComponent($publisher, $resolver);
        $this->fire($comment, 'afterCreate', (object) array(
            'id' => 'c1',
            'relatedTo' => 'conversationroom',
            'relatedId' => 'room-1',
            'comment' => 'hi',
        ));

        $vote = new ConversationVoteLiveEventsComponent($publisher, $resolver);
        $this->fire($vote, 'afterCreate', (object) array(
            'id' => 'v1',
            'relatedTo' => 'conversationrooms',
            'relatedId' => 'room-1',
            'vote' => true,
        ));

        $conversation = new ConversationLiveEventsComponent($publisher, $resolver);
        $this->fire($conversation, 'afterCreate', (object) array(
            'id' => 'room-1',
            'projectId' => 'project-1',
            'subject' => 'Hello',
        ));

        $this->assertEquals(array(
            'issue.status.changed',
            'milestone.created',
            'conversation.comment.created',
            'conversation.vote.added',
            'conversation.created',
        ), array_column($posted, 'eventName'));
        $this->assertEquals(1, $posted[0]['schemaVersion']);
        $this->assertNotEmpty($posted[0]['eventId']);
        $this->assertEquals('project-1', $posted[0]['projectId']);
    }

    public function testPublisherFailOpenDoesNotThrow()
    {
        $publisher = new HermesPublisher(function () {
            throw new \RuntimeException('hermes down');
        });
        $component = new IssueLiveEventsComponent($publisher, $this->createStubResolver('project-1'));
        $this->fire($component, 'afterCreate', (object) array(
            'id' => 'issue-1',
            'projectId' => 'project-1',
            'subject' => 'x',
        ));
        $this->assertTrue(true);
    }

    public function testPublisherFailOpenOnUnauthorizedDoesNotThrow()
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', 'http://hermes.test/publish');
        $response = new \GuzzleHttp\Psr7\Response(401, array(), '{"error":"unauthorized"}');
        $publisher = new HermesPublisher(function () use ($request, $response) {
            throw new \GuzzleHttp\Exception\ClientException('Unauthorized', $request, $response);
        });

        $envelope = $publisher->publishDomainEvent(
            EventNames::ISSUE_CREATED,
            'project-1',
            'issue',
            'issue-1',
            array('subject' => 'x')
        );

        $this->assertNotNull($envelope);
        $this->assertEquals(EventNames::ISSUE_CREATED, $envelope['eventName']);
    }

    public function testPublisherFailOpenOnTimeoutDoesNotThrow()
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', 'http://hermes.test/publish');
        $publisher = new HermesPublisher(function () use ($request) {
            throw new \GuzzleHttp\Exception\ConnectException(
                'cURL error 28: Operation timed out',
                $request
            );
        });

        $envelope = $publisher->publishDomainEvent(
            EventNames::ISSUE_CREATED,
            'project-1',
            'issue',
            'issue-1',
            array('subject' => 'x')
        );

        $this->assertNotNull($envelope);
        $this->assertEquals(EventNames::ISSUE_CREATED, $envelope['eventName']);
    }

    public function testEmptyChangesAreEncodedAsJsonObject()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });

        $publisher->publishDomainEvent(
            'workflow.agent.run.requested',
            'runtimes',
            'workflowrun',
            'run-1',
            array(),
            array()
        );

        $this->assertCount(1, $posted);
        $json = json_encode($posted[0]);
        $this->assertStringContainsString('"changes":{}', $json);
        $this->assertStringNotContainsString('"changes":[]', $json);
    }

    public function testNotificationCreatedEnvelopeUsesUserScope()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });

        $publisher->publishDomainEvent(
            'notification.created',
            'user:user-42',
            'systemnotification',
            'sn-1',
            array('message' => 'You were mentioned'),
            array('recipientId' => 'snr-1', 'recipientUserId' => 'user-42')
        );

        $this->assertCount(1, $posted);
        $this->assertEquals('notification.created', $posted[0]['eventName']);
        $this->assertEquals('user:user-42', $posted[0]['projectId']);
        $this->assertEquals('systemnotification', $posted[0]['resource']['type']);
        $this->assertEquals('sn-1', $posted[0]['resource']['id']);
        $this->assertEquals('You were mentioned', $posted[0]['changes']['message']);
        $this->assertEquals('snr-1', $posted[0]['meta']['recipientId']);
        $this->assertEquals('user-42', $posted[0]['meta']['recipientUserId']);
        $this->assertEquals(1, $posted[0]['schemaVersion']);
    }

    public function testNotificationLiveEventsPicksAllowlistedFields()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new NotificationLiveEvents($publisher);

        $events->publishCreated(
            (object) array(
                'id' => 'snr-1',
                'userId' => 'user-42',
            ),
            (object) array(
                'id' => 'sn-2',
                'description' => 'Assigned',
                'context' => '{"issueId":"i1"}',
                'createdUser' => 'user-1',
                'createdUserName' => 'Alice',
                'dateCreated' => '2026-08-20 10:00:00',
                'audit' => array('ignored' => true),
                'metadata' => array(),
            )
        );

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::NOTIFICATION_CREATED, $posted[0]['eventName']);
        $this->assertEquals('Assigned', $posted[0]['changes']['description']);
        $this->assertArrayNotHasKey('audit', $posted[0]['changes']);
        $this->assertArrayNotHasKey('metadata', $posted[0]['changes']);
    }

    public function testAgentRunRequestGoesToTheAgentsUserScopeWithIdsOnly()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new AgentRunLiveEvents($publisher);

        $events->requested(array(
            'id' => 'step-1',
            'runId' => 'run-1',
            'workflowId' => 'workflow-1',
            'actorUserId' => 'user-agent',
            'entityType' => 'issue',
            'entityId' => 'issue-1',
            'prompt' => 'Secret plan',
        ));
        $events->requested(array('id' => 'step-2', 'runId' => 'run-1', 'workflowId' => 'workflow-1'));

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::WORKFLOW_AGENT_RUN_REQUESTED, $posted[0]['eventName']);
        $this->assertEquals('user:user-agent', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'workflowRun', 'id' => 'run-1'), $posted[0]['resource']);
        $this->assertEquals(new \stdClass(), $posted[0]['changes']);
        $this->assertEquals(array(
            'workflowId' => 'workflow-1',
            'stepId' => 'step-1',
            'entityType' => 'issue',
            'entityId' => 'issue-1',
        ), $this->metaWithoutActor($posted[0]));
        $this->assertStringNotContainsString('Secret plan', json_encode($posted[0]));
    }

    public function testAgentRetryRequestGoesToTheAgentsUserScopeWithIdsOnly()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new AgentRetryLiveEvents($publisher);

        $events->retryRequested(array(
            'blockId' => 'block-1',
            'issueId' => 'issue-1',
            'agentId' => 'agent-1',
            'attempt' => 2,
            'agentUserId' => 'user-agent',
            'delegable' => false,
        ));
        $events->retryRequested(array('blockId' => 'block-2', 'issueId' => 'issue-1'));

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::AGENT_RETRY_REQUESTED, $posted[0]['eventName']);
        $this->assertEquals('user:user-agent', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'agentblock', 'id' => 'block-1'), $posted[0]['resource']);
        $this->assertEquals(array(
            'blockId' => 'block-1',
            'issueId' => 'issue-1',
            'agentId' => 'agent-1',
            'attempt' => 2,
        ), $this->metaWithoutActor($posted[0]));
    }

    public function testADelegableAgentsRetryRequestAlsoGoesToTheRuntimes()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });

        (new AgentRetryLiveEvents($publisher))->retryRequested(array(
            'blockId' => 'block-1',
            'issueId' => 'issue-1',
            'agentId' => 'agent-1',
            'attempt' => 1,
            'agentUserId' => 'user-agent',
            'delegable' => true,
        ));

        $this->assertSame(array('user:user-agent', 'runtimes'), array_column($posted, 'projectId'));
    }

    public function testStartedRunIsPublishedToItsProjectWithIdsOnly()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new WorkflowRunLiveEvents($publisher);

        $this->assertTrue($events->started(array(
            'runId' => 'run-1',
            'workflowId' => 'workflow-1',
            'workflowVersionId' => 'version-1',
            'projectId' => 'project-1',
            'entityType' => 'Issue',
            'entityId' => 'issue-1',
            'inputs' => array('subject' => 'Secret subject'),
        )));
        $this->assertTrue(
            $events->started(array('runId' => 'run-2', 'workflowId' => 'workflow-1', 'workflowVersionId' => 'version-1'))
        );
        $this->assertTrue($events->started(array('projectId' => 'project-1', 'workflowId' => 'workflow-1')));

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::WORKFLOW_RUN_STARTED, $posted[0]['eventName']);
        $this->assertEquals('project-1', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'workflowRun', 'id' => 'run-1'), $posted[0]['resource']);
        $this->assertEquals(array(
            'workflowId' => 'workflow-1',
            'workflowVersionId' => 'version-1',
            'entityType' => 'Issue',
            'entityId' => 'issue-1',
        ), $this->metaWithoutActor($posted[0]));
        $this->assertStringNotContainsString('Secret subject', json_encode($posted[0]));
    }

    public function testAnUndeliveredStartIsReportedAsNotDelivered()
    {
        $publisher = new HermesPublisher(function ($envelope) {
            throw new \RuntimeException('Hermes is down');
        });
        $events = new WorkflowRunLiveEvents($publisher);

        $this->assertFalse($events->started(array(
            'runId' => 'run-1',
            'workflowId' => 'workflow-1',
            'workflowVersionId' => 'version-1',
            'projectId' => 'project-1',
        )));
    }

    public function testFinishedRunIsPublishedToItsProjectWithIdsOnly()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new WorkflowRunLiveEvents($publisher);

        $events->finished(array(
            'runId' => 'run-1',
            'workflowId' => 'workflow-1',
            'projectId' => 'project-1',
            'status' => 'failed',
            'test' => false,
            'entityType' => 'issue',
            'entityId' => 'issue-1',
            'error' => 'Secret failure',
        ));
        $events->finished(array('runId' => 'run-2', 'workflowId' => 'workflow-1', 'status' => 'completed'));

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::WORKFLOW_RUN_FINISHED, $posted[0]['eventName']);
        $this->assertEquals('project-1', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'workflowRun', 'id' => 'run-1'), $posted[0]['resource']);
        $this->assertEquals(array(
            'workflowId' => 'workflow-1',
            'status' => 'failed',
            'test' => false,
            'entityType' => 'issue',
            'entityId' => 'issue-1',
        ), $this->metaWithoutActor($posted[0]));
        $this->assertStringNotContainsString('Secret failure', json_encode($posted[0]));
    }

    public function testDelegableAgentRunRequestAlsoGoesToTheRuntimesScope()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new AgentRunLiveEvents($publisher);
        $step = array(
            'id' => 'step-1',
            'runId' => 'run-1',
            'workflowId' => 'workflow-1',
            'actorUserId' => 'user-agent',
            'entityType' => 'issue',
            'entityId' => 'issue-1',
            'prompt' => 'Secret plan',
        );

        $events->requested($step + array('delegable' => false));
        $this->assertSame(array('user:user-agent'), array_column($posted, 'projectId'));

        $posted = array();
        $events->requested($step + array('delegable' => true));

        $this->assertSame(array('user:user-agent', 'runtimes'), array_column($posted, 'projectId'));
        $this->assertEquals(EventNames::WORKFLOW_AGENT_RUN_REQUESTED, $posted[1]['eventName']);
        $this->assertEquals(array('type' => 'workflowRun', 'id' => 'run-1'), $posted[1]['resource']);
        $this->assertEquals($this->metaWithoutActor($posted[0]), $this->metaWithoutActor($posted[1]));
        $this->assertStringNotContainsString('Secret plan', json_encode($posted[1]));
    }

    public function testMentionPublishesUserScopedEventWithIdsOnly()
    {
        $posted = array();
        $events = new MentionLiveEvents(new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        }));

        $events->publishMentioned((object) array(
            'id' => 'm-1', 'userId' => 'user-42', 'relatedTo' => 'comment', 'relatedId' => 'c-1',
            'projectId' => 'project-1', 'createdUser' => 'user-1',
        ));
        $events->publishMentioned((object) array(
            'id' => 'm-2', 'userId' => 'user-43', 'relatedTo' => 'comment', 'relatedId' => 'c-1',
            'projectId' => 'project-1', 'createdUser' => 'user-1',
        ));
        $this->assertNull($events->publishMentioned((object) array('id' => 'm-3')));

        $this->assertCount(2, $posted);
        $this->assertEquals(EventNames::USER_MENTIONED, $posted[0]['eventName']);
        $this->assertEquals('user:user-42', $posted[0]['projectId']);
        $this->assertEquals('user:user-43', $posted[1]['projectId']);
        $this->assertEquals('m-1', $posted[0]['meta']['mentionId']);
        $this->assertEquals('user-1', $posted[0]['meta']['actorId']);
        $this->assertEquals('project-1', $posted[0]['meta']['projectId']);
    }

    public function testMentionPublishFailsOpenWhenHermesIsDown()
    {
        $events = new MentionLiveEvents(new HermesPublisher(function () {
            throw new \RuntimeException('Hermes down');
        }));

        $row = (object) array('id' => 'm-1', 'userId' => 'user-42', 'relatedTo' => 'comment', 'relatedId' => 'c-1');
        $envelope = $events->publishMentioned($row);

        $this->assertEquals(EventNames::USER_MENTIONED, $envelope['eventName']);
    }

    public function testSearchSemanticChangedGoesToAresWithTypeResourceAndRecordIdOnly()
    {
        $posted = array();
        $events = new SearchLiveEvents(new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        }));

        $events->publishSemanticChanged('issue', 'issue', 'i-1');
        $this->assertNull($events->publishSemanticChanged('issue', 'issue', ''));

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::SEARCH_SEMANTIC_CHANGED, $posted[0]['eventName']);
        $this->assertEquals('service:ares', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'issue', 'id' => 'i-1'), $posted[0]['resource']);
        $this->assertEquals(array('type' => 'issue', 'resource' => 'issue', 'recordId' => 'i-1'), $posted[0]['changes']);
    }

    public function testSearchSemanticChangedFailsOpenWhenHermesIsDown()
    {
        $events = new SearchLiveEvents(new HermesPublisher(function () {
            throw new \RuntimeException('Hermes down');
        }));

        $envelope = $events->publishSemanticChanged('issue', 'issue', 'i-1');

        // Fails open, but reports the lost event so the reindex counts it as failed
        $this->assertNull($envelope);
    }

    public function testNotificationLiveEventsIncludesRelatedToAndRelatedIdWhenSet()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $events = new NotificationLiveEvents($publisher);

        $events->publishCreated(
            (object) array('id' => 'snr-1', 'userId' => 'user-42'),
            (object) array(
                'id' => 'sn-3',
                'description' => 'Assigned',
                'relatedTo' => 'issue',
                'relatedId' => 'i1',
            )
        );
        $events->publishCreated(
            (object) array('id' => 'snr-2', 'userId' => 'user-42'),
            (object) array(
                'id' => 'sn-4',
                'description' => 'Legacy',
                'relatedTo' => null,
                'relatedId' => null,
            )
        );

        $this->assertCount(2, $posted);
        $this->assertEquals('issue', $posted[0]['changes']['relatedTo']);
        $this->assertEquals('i1', $posted[0]['changes']['relatedId']);
        $this->assertArrayNotHasKey('relatedTo', $posted[1]['changes']);
        $this->assertArrayNotHasKey('relatedId', $posted[1]['changes']);
    }

    public function testIdeaCreatePublishesTitleAndStatus()
    {
        $posted = array();
        $this->fire($this->make(IdeaLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'idea-1',
            'projectId' => 'project-9',
            'title' => 'Faster boards',
            'description' => 'Long text',
            'status' => 'draft',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.created', $posted[0]['eventName']);
        $this->assertEquals('project-9', $posted[0]['projectId']);
        $this->assertEquals('idea', $posted[0]['resource']['type']);
        $this->assertEquals('idea-1', $posted[0]['resource']['id']);
        $this->assertEquals(array('title' => 'Faster boards', 'status' => 'draft'), $posted[0]['changes']);
        $this->assertEquals(array('ideaId' => 'idea-1'), $this->metaWithoutActor($posted[0]));
    }

    public function testIdeaUpdatePublishesOnlyChangedTrackedFields()
    {
        $posted = array();
        $component = $this->make(IdeaLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'idea-1',
            'projectId' => 'project-1',
            'audit' => array(
                'status' => array('old' => 'draft', 'new' => 'planning'),
                'modifiedUser' => array('old' => 'u1', 'new' => 'u2'),
            ),
        ));
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'idea-1',
            'projectId' => 'project-1',
            'audit' => array(
                'modifiedUser' => array('old' => 'u1', 'new' => 'u2'),
            ),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.updated', $posted[0]['eventName']);
        $this->assertEquals(array('status' => 'planning'), $posted[0]['changes']);
        $this->assertEquals('idea-1', $posted[0]['meta']['ideaId']);
    }

    public function testDocCreatePublishesTitleOwnerAndLockedWithoutContent()
    {
        $posted = array();
        $this->fire($this->make(DocLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'doc-1',
            'projectId' => 'project-3',
            'title' => 'Spec',
            'ownerId' => 'user-1',
            'locked' => false,
            'html' => '<p>secret</p>',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('doc.created', $posted[0]['eventName']);
        $this->assertEquals('project-3', $posted[0]['projectId']);
        $this->assertEquals('doc', $posted[0]['resource']['type']);
        $this->assertEquals('doc-1', $posted[0]['resource']['id']);
        $this->assertEquals(array('title' => 'Spec', 'ownerId' => 'user-1', 'locked' => false), $posted[0]['changes']);
        $this->assertEquals(array('docId' => 'doc-1'), $this->metaWithoutActor($posted[0]));
    }

    public function testDocUpdatePublishesOnlyChangedTrackedFields()
    {
        $posted = array();
        $component = $this->make(DocLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'projectId' => 'project-1',
            'audit' => array(
                'locked' => array('old' => false, 'new' => true),
                'modifiedUser' => array('old' => 'u1', 'new' => 'u2'),
            ),
        ));
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'doc-1',
            'projectId' => 'project-1',
            'audit' => array('modifiedUser' => array('old' => 'u1', 'new' => 'u2')),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('doc.updated', $posted[0]['eventName']);
        $this->assertEquals(array('locked' => true), $posted[0]['changes']);
        $this->assertEquals('doc-1', $posted[0]['meta']['docId']);
    }

    public function testDocDeletePublishesDocDeleted()
    {
        $posted = array();
        $this->fire($this->make(DocLiveEventsComponent::class, $posted), 'afterDelete', (object) array(
            'id' => 'doc-1',
            'projectId' => 'project-1',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('doc.deleted', $posted[0]['eventName']);
        $this->assertEquals('doc-1', $posted[0]['resource']['id']);
        $this->assertEquals('doc-1', $posted[0]['meta']['docId']);
    }

    public function testIdeaMessageCreatePublishesKindWithoutBody()
    {
        $posted = array();
        $this->fire($this->make(IdeamessageLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'msg-1',
            'ideaId' => 'idea-1',
            'body' => 'secret text',
            'kind' => 'user',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.message.created', $posted[0]['eventName']);
        $this->assertEquals('ideamessage', $posted[0]['resource']['type']);
        $this->assertEquals(array('kind' => 'user'), $posted[0]['changes']);
        $this->assertEquals(array('ideaId' => 'idea-1'), $this->metaWithoutActor($posted[0]));
    }

    public function testIdeaPlanCreatePublishesVersionAndStatusWithoutBody()
    {
        $posted = array();
        $this->fire($this->make(IdeaplanLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'plan-1',
            'ideaId' => 'idea-1',
            'version' => 2,
            'body' => 'plan text',
            'status' => 'draft',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.plan.created', $posted[0]['eventName']);
        $this->assertEquals('ideaplan', $posted[0]['resource']['type']);
        $this->assertEquals(array('version' => 2, 'status' => 'draft'), $posted[0]['changes']);
        $this->assertEquals(array('ideaId' => 'idea-1', 'version' => 2), $this->metaWithoutActor($posted[0]));
    }

    public function testIdeaPlanStatusChangedOnlyWhenStatusOrErrorChanged()
    {
        $posted = array();
        $component = $this->make(IdeaplanLiveEventsComponent::class, $posted);
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'plan-1',
            'ideaId' => 'idea-1',
            'version' => 2,
            'status' => 'failed',
            'error' => 'Ares timeout',
            'audit' => array(
                'error' => array('old' => null, 'new' => 'Ares timeout'),
            ),
        ));
        $this->fire($component, 'afterUpdate', (object) array(
            'id' => 'plan-1',
            'ideaId' => 'idea-1',
            'version' => 2,
            'status' => 'failed',
            'audit' => array(
                'body' => array('old' => 'a', 'new' => 'b'),
            ),
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.plan.status.changed', $posted[0]['eventName']);
        $this->assertEquals(array('status' => 'failed', 'error' => 'Ares timeout'), $posted[0]['changes']);
        $this->assertEquals(array('ideaId' => 'idea-1', 'version' => 2), $this->metaWithoutActor($posted[0]));
    }

    public function testIdeaPlanIssueCreatePublishesKeyAndIssueId()
    {
        $posted = array();
        $this->fire($this->make(IdeaplanissueLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'pi-1',
            'ideaId' => 'idea-1',
            'ideaplanId' => 'plan-1',
            'key' => 'T1',
            'issueId' => 'issue-7',
        ));

        $this->assertCount(1, $posted);
        $this->assertEquals('idea.planissue.created', $posted[0]['eventName']);
        $this->assertEquals('ideaplanissue', $posted[0]['resource']['type']);
        $this->assertEquals(array('key' => 'T1', 'issueId' => 'issue-7'), $posted[0]['changes']);
        $this->assertEquals(array('ideaId' => 'idea-1', 'ideaplanId' => 'plan-1'), $this->metaWithoutActor($posted[0]));
    }

    public function testResolverResolvesIdeaChildrenThroughTheIdea()
    {
        $resolver = new class extends ProjectIdResolver {
            public $lookups = array();
            protected function findById($shortName, $id)
            {
                $this->lookups[] = array($shortName, $id);
                return (object) array('id' => $id, 'projectId' => 'project-idea');
            }
        };

        $this->assertEquals('project-idea', $resolver->resolve((object) array('ideaId' => 'idea-1')));
        $this->assertEquals(array(array('Idea', 'idea-1')), $resolver->lookups);

        $resolver->lookups = array();
        $resolver->resolve((object) array('ideaId' => 'idea-1', 'issueId' => 'issue-1'));
        $this->assertEquals(array(array('Idea', 'idea-1')), $resolver->lookups);

        $resolver->lookups = array();
        $resolver->resolve((object) array('issueId' => 'issue-1'));
        $this->assertEquals(array(array('Issue', 'issue-1')), $resolver->lookups);
    }

    public function testPublisherRejectsUnknownEventNames()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });

        $this->assertNull($publisher->publishDomainEvent(
            'issue.deleted',
            'project-1',
            'issue',
            'issue-1'
        ));
        $this->assertSame(array(), $posted);
    }

    public function testPublisherDropsAnEventTheRegistryDisables()
    {
        $posted = array();
        $registry = new EventRegistry(array(
            EventNames::ISSUE_CREATED => array('scopes' => array('project'), 'channels' => array('hermes'), 'enabled' => false),
            EventNames::MILESTONE_CREATED => array('scopes' => array('project'), 'channels' => array('hermes'), 'enabled' => true),
        ));
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        }, $registry);

        $this->assertNull($publisher->publishDomainEvent(EventNames::ISSUE_CREATED, 'project-1', 'issue', 'issue-1'));
        $this->assertNotNull($publisher->publishDomainEvent(EventNames::MILESTONE_CREATED, 'project-1', 'milestone', 'm-1'));
        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::MILESTONE_CREATED, $posted[0]['eventName']);
    }

    public function testPublisherDropsAPlannedEvent()
    {
        $posted = array();
        $registry = new EventRegistry(array(
            'thing.created' => array(
                'scopes' => array('project'), 'channels' => array('hermes'), 'enabled' => true, 'planned' => true,
            ),
        ));
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        }, $registry);

        $this->assertNull($publisher->publishDomainEvent('thing.created', 'project-1', 'thing', 'thing-1'));
        $this->assertSame(array(), $posted);
        $this->assertFalse(EventNames::isAllowed('thing.created'));
        $this->assertNotContains('thing.created', EventNames::allowed());
    }

    public function testPublisherDropsAWorkflowOnlyEvent()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });

        $this->assertNull($publisher->publishDomainEvent('comment.added', 'project-1', 'comment', 'comment-1'));
        $this->assertSame(array(), $posted);
    }

    public function testAccessChangePublishesUserScopedEventWithUserIdOnly()
    {
        $posted = array();
        $component = $this->make(UserAccessLiveEventsComponent::class, $posted);

        $component->afterAccessChange(new Event('afterAccessChange', $component), null, 'user-42');

        $this->assertCount(1, $posted);
        $this->assertEquals(EventNames::USER_ACCESS_CHANGED, $posted[0]['eventName']);
        $this->assertEquals('user:user-42', $posted[0]['projectId']);
        $this->assertEquals(array('type' => 'user', 'id' => 'user-42'), $posted[0]['resource']);
        $this->assertEquals(new \stdClass(), $posted[0]['changes']);
        $this->assertSame(array(), $this->metaWithoutActor($posted[0]));
    }

    public function testAccessChangeWithoutUserIdPublishesNothing()
    {
        $posted = array();
        $component = $this->make(UserAccessLiveEventsComponent::class, $posted);

        $component->publishAccessChanged('');
        $component->publishAccessChanged(null);

        $this->assertCount(0, $posted);
    }

    public function testAccessChangeFailsOpenWhenHermesIsDown()
    {
        $publisher = new HermesPublisher(function () {
            throw new \RuntimeException('hermes down');
        });
        $component = new UserAccessLiveEventsComponent($publisher, $this->createStubResolver(null));

        $component->publishAccessChanged('user-42');

        $this->assertTrue(true);
    }

    public function testMembershipCreateAndDeletePublishAccessChangedForTheMember()
    {
        $posted = array();
        $membership = new MembershipLiveEventsComponent($this->make(UserAccessLiveEventsComponent::class, $posted));
        $model = (object) array('id' => 'm-1', 'projectId' => 'project-9', 'userId' => 'user-7');

        $this->fire($membership, 'afterCreate', $model);
        $this->fire($membership, 'afterDelete', $model);

        $this->assertCount(2, $posted);
        foreach ($posted as $envelope) {
            $this->assertEquals(EventNames::USER_ACCESS_CHANGED, $envelope['eventName']);
            $this->assertEquals('user:user-7', $envelope['projectId']);
            $this->assertEquals('user-7', $envelope['resource']['id']);
            $this->assertEquals(new \stdClass(), $envelope['changes']);
        }
    }

    public function testMembershipWithoutUserPublishesNothing()
    {
        $posted = array();
        $membership = new MembershipLiveEventsComponent($this->make(UserAccessLiveEventsComponent::class, $posted));

        $this->fire($membership, 'afterCreate', (object) array('id' => 'm-1', 'projectId' => 'project-9'));

        $this->assertCount(0, $posted);
    }

    public function testSyncedMembershipsPublishAccessChangedOncePerUser()
    {
        $posted = array();
        $membership = new MembershipLiveEventsComponent($this->make(UserAccessLiveEventsComponent::class, $posted));

        $membership->publishForMembers(array(
            (object) array('id' => 'm-1', 'projectId' => 'project-1', 'userId' => 'user-7'),
            (object) array('id' => 'm-2', 'projectId' => 'project-2', 'userId' => 'user-7'),
            (object) array('id' => 'm-3', 'projectId' => 'project-2', 'userId' => 'user-8'),
            (object) array('id' => 'm-4', 'projectId' => 'project-3'),
        ));

        $this->assertCount(2, $posted);
        $this->assertEquals(EventNames::USER_ACCESS_CHANGED, $posted[0]['eventName']);
        $this->assertEquals('user:user-7', $posted[0]['projectId']);
        $this->assertEquals('user:user-8', $posted[1]['projectId']);
    }

    public function testUserroleCreateDeleteAndMoveToAnotherUserPublishAccessChanged()
    {
        $posted = array();
        $userrole = new UserroleLiveEventsComponent($this->make(UserAccessLiveEventsComponent::class, $posted));
        $model = (object) array('id' => 'ur-1', 'userId' => 'user-7', 'roleId' => 'role-1');

        $this->fire($userrole, 'afterCreate', $model);
        $this->fire($userrole, 'afterDelete', $model);
        $this->assertCount(2, $posted);
        $this->assertEquals('user:user-7', $posted[0]['projectId']);
        $this->assertEquals(EventNames::USER_ACCESS_CHANGED, $posted[1]['eventName']);

        $posted = array();
        $moved = (object) array('id' => 'ur-1', 'userId' => 'user-8', 'roleId' => 'role-1',
            'audit' => array('userId' => array('old' => 'user-7', 'new' => 'user-8')));
        $this->fire($userrole, 'afterUpdate', $moved);
        $this->assertEquals(array('user:user-8', 'user:user-7'), array_column($posted, 'projectId'));
    }

    public function testUserroleRoleChangePublishesOnceAndUnrelatedUpdatePublishesNothing()
    {
        $posted = array();
        $userrole = new UserroleLiveEventsComponent($this->make(UserAccessLiveEventsComponent::class, $posted));

        $this->fire($userrole, 'afterUpdate', (object) array('id' => 'ur-1', 'userId' => 'user-7',
            'audit' => array('roleId' => array('old' => 'r-1', 'new' => 'r-2'))));
        $this->assertCount(1, $posted);

        $posted = array();
        $this->fire($userrole, 'afterUpdate', (object) array('id' => 'ur-1', 'userId' => 'user-7',
            'audit' => array('dateModified' => array('old' => 'a', 'new' => 'b'))));
        $this->assertCount(0, $posted);
    }

    /**
     * @param array $envelope
     * @return array
     */
    protected function metaWithoutActor(array $envelope)
    {
        return array_diff_key($envelope['meta'], array('actorName' => true));
    }

    public function testChatroomCreatedGoesToEachParticipantsUserScopeNeverTheProject()
    {
        $posted = array();
        $this->fire($this->makeChatroom(ChatroomLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'room-1',
            'projectId' => 'project-1',
            'roomType' => 'group',
            'subject' => 'Design crew',
            'createdUser' => 'user-a',
        ));

        $this->assertCount(2, $posted);
        $this->assertSame(array('user:user-a', 'user:user-b'), array_column($posted, 'projectId'));
        foreach ($posted as $envelope) {
            $this->assertSame('chatroom.created', $envelope['eventName']);
            $this->assertSame('chatroom', $envelope['resource']['type']);
            $this->assertSame('room-1', $envelope['resource']['id']);
            $this->assertSame('Design crew', $envelope['changes']['subject']);
            $this->assertSame('project-1', $envelope['meta']['projectId']);
            $this->assertSame('group', $envelope['meta']['roomType']);
        }
    }

    public function testChatroomCreatedReachesFoundersBeforeTheirConverserRowsExist()
    {
        $posted = array();
        $this->fire($this->makeChatroom(ChatroomLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'room-2',
            'projectId' => 'project-1',
            'roomType' => 'direct',
            'createdUser' => 'user-a',
            'directUserId' => 'user-d',
        ));

        $this->assertSame(array('user:user-a', 'user:user-d'), array_column($posted, 'projectId'));
        $this->assertSame(array('chatroom.created', 'chatroom.created'), array_column($posted, 'eventName'));
    }

    public function testChatroomUpdatedOnlyWhenAVisibleFieldChanged()
    {
        $untouched = array();
        $this->fire($this->makeChatroom(ChatroomLiveEventsComponent::class, $untouched), 'afterUpdate', (object) array(
            'id' => 'room-1',
            'projectId' => 'project-1',
            'audit' => array('dateModified' => array('old' => 'a', 'new' => 'b')),
        ));
        $this->assertSame(array(), $untouched);

        $renamed = array();
        $this->fire($this->makeChatroom(ChatroomLiveEventsComponent::class, $renamed), 'afterUpdate', (object) array(
            'id' => 'room-1',
            'projectId' => 'project-1',
            'roomType' => 'group',
            'subject' => 'New name',
            'audit' => array('subject' => array('old' => 'Old name', 'new' => 'New name')),
        ));
        $this->assertCount(2, $renamed);
        $this->assertSame('chatroom.updated', $renamed[0]['eventName']);
        $this->assertSame(array('subject' => 'New name'), $renamed[0]['changes']);
        $this->assertSame(array('user:user-a', 'user:user-b'), array_column($renamed, 'projectId'));
    }

    public function testChatroomCommentEventsGoToEachParticipantAndIgnoreOtherComments()
    {
        $ignored = array();
        $component = $this->makeChatroom(ChatroomCommentLiveEventsComponent::class, $ignored);
        $this->fire($component, 'afterCreate', (object) array(
            'id' => 'c1', 'relatedTo' => 'conversationrooms', 'relatedId' => 'room-9',
        ));
        $this->fire($component, 'afterCreate', (object) array(
            'id' => 'c1', 'relatedTo' => 'issue', 'relatedId' => 'issue-1',
        ));
        $this->assertSame(array(), $ignored);

        $created = array();
        $this->fire($this->makeChatroom(ChatroomCommentLiveEventsComponent::class, $created), 'afterCreate', (object) array(
            'id' => 'c2',
            'relatedTo' => 'chatrooms',
            'relatedId' => 'room-1',
            'comment' => 'hello',
        ));
        $this->assertCount(2, $created);
        $this->assertSame(array('user:user-a', 'user:user-b'), array_column($created, 'projectId'));
        $this->assertSame('chatroom.comment.created', $created[0]['eventName']);
        $this->assertSame('comment', $created[0]['resource']['type']);
        $this->assertSame('hello', $created[0]['changes']['comment']);
        $this->assertSame('room-1', $created[0]['meta']['chatRoomId']);
        $this->assertSame('project-1', $created[0]['meta']['projectId']);

        $updated = array();
        $this->fire($this->makeChatroom(ChatroomCommentLiveEventsComponent::class, $updated), 'afterUpdate', (object) array(
            'id' => 'c2',
            'relatedTo' => 'chatrooms',
            'relatedId' => 'room-1',
            'audit' => array('comment' => array('old' => 'hello', 'new' => 'hi')),
        ));
        $this->assertSame('chatroom.comment.updated', $updated[0]['eventName']);
        $this->assertSame(array('comment' => 'hi'), $updated[0]['changes']);

        $deleted = array();
        $this->fire($this->makeChatroom(ChatroomCommentLiveEventsComponent::class, $deleted), 'afterDelete', (object) array(
            'id' => 'c2',
            'relatedTo' => 'chatrooms',
            'relatedId' => 'room-1',
        ));
        $this->assertCount(2, $deleted);
        $this->assertSame('chatroom.comment.deleted', $deleted[0]['eventName']);
    }

    public function testChatroomCommentUpdateWithoutVisibleChangesPublishesNothing()
    {
        $posted = array();
        $this->fire($this->makeChatroom(ChatroomCommentLiveEventsComponent::class, $posted), 'afterUpdate', (object) array(
            'id' => 'c2',
            'relatedTo' => 'chatrooms',
            'relatedId' => 'room-1',
            'audit' => array(),
        ));
        $this->assertSame(array(), $posted);
    }

    public function testChatroomFanOutStopsAfterHermesIsUnreachable()
    {
        $attempts = 0;
        $publisher = new HermesPublisher(function ($envelope) use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('hermes down');
        });
        $records = new class {
            public function participantIds($roomId)
            {
                return array('user-a', 'user-b', 'user-c');
            }
            public function room($roomId)
            {
                return array('id' => 'room-1', 'projectId' => 'project-1');
            }
        };
        $this->fire(new ChatroomCommentLiveEventsComponent($publisher, $this->createStubResolver('project-1'), $records), 'afterCreate', (object) array(
            'id' => 'c2', 'relatedTo' => 'chatrooms', 'relatedId' => 'room-1', 'comment' => 'hello',
        ));
        $this->assertSame(1, $attempts);
    }

    public function testConversationCommentComponentIgnoresChatroomComments()
    {
        $posted = array();
        $this->fire($this->make(ConversationCommentLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'c3', 'relatedTo' => 'chatrooms', 'relatedId' => 'room-1', 'comment' => 'private',
        ));
        $this->assertSame(array(), $posted);
    }

    public function testAddedConverserGetsChatroomCreatedOnTheirOwnScopeOnly()
    {
        $posted = array();
        $this->fire($this->makeChatroom(ConverserLiveEventsComponent::class, $posted), 'afterCreate', (object) array(
            'id' => 'cv-1',
            'chatRoomId' => 'room-1',
            'userId' => 'user-c',
        ));

        $this->assertCount(1, $posted);
        $this->assertSame('chatroom.created', $posted[0]['eventName']);
        $this->assertSame('user:user-c', $posted[0]['projectId']);
        $this->assertSame('room-1', $posted[0]['resource']['id']);
        $this->assertSame('Design crew', $posted[0]['changes']['subject']);
        $this->assertSame('project-1', $posted[0]['meta']['projectId']);
    }

    public function testChatroomEventsFailOpenWhenParticipantsCannotBeRead()
    {
        $posted = array();
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $records = new class {
            public function participantIds($roomId)
            {
                throw new \RuntimeException('db down');
            }
            public function room($roomId)
            {
                throw new \RuntimeException('db down');
            }
        };
        $this->fire(new ChatroomLiveEventsComponent($publisher, $this->createStubResolver('project-1'), $records), 'afterCreate', (object) array(
            'id' => 'room-1', 'projectId' => 'project-1',
        ));
        $this->fire(new ConverserLiveEventsComponent($publisher, $this->createStubResolver('project-1'), $records), 'afterCreate', (object) array(
            'chatRoomId' => 'room-1', 'userId' => 'user-c',
        ));
        $this->assertSame(array(), $posted);
    }

    /**
     * @param string $class
     * @param array $posted
     * @return object
     */
    protected function makeChatroom($class, array &$posted)
    {
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        $records = new class {
            public function participantIds($roomId)
            {
                return $roomId === 'room-1' ? array('user-a', 'user-b') : array();
            }
            public function room($roomId)
            {
                return $roomId === 'room-1' ? array(
                    'id' => 'room-1',
                    'roomType' => 'group',
                    'projectId' => 'project-1',
                    'createdUser' => 'user-a',
                    'directUserId' => '',
                    'subject' => 'Design crew',
                    'issueId' => '',
                ) : null;
            }
        };
        return new $class($publisher, $this->createStubResolver('project-1'), $records);
    }

    /**
     * @param string $class
     * @param array $posted
     * @return object
     */
    protected function make($class, array &$posted)
    {
        $publisher = new HermesPublisher(function ($envelope) use (&$posted) {
            $posted[] = $envelope;
        });
        return new $class($publisher, $this->createStubResolver('project-1'));
    }

    /**
     * @param object $component
     * @param string $hook
     * @param mixed $model
     * @return void
     */
    protected function fire($component, $hook, $model)
    {
        $component->{$hook}(new Event($hook, $component), null, $model);
    }

    /**
     * @param string $projectId
     * @return object
     */
    protected function createStubResolver($projectId)
    {
        return new class($projectId) {
            private $projectId;
            public function __construct($projectId)
            {
                $this->projectId = $projectId;
            }
            public function resolve($model)
            {
                return isset($model->projectId) && $model->projectId
                    ? $model->projectId
                    : $this->projectId;
            }
        };
    }
}
