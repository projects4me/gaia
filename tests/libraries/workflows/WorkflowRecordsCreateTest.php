<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\MVC\Models\Comment;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\Models\Issuetype;
use Gaia\MVC\Models\User;
use Gaia\Tests\Libraries\Security\AgentTestFixtures;
use PHPUnit\Framework\TestCase;

/**
 * A record a workflow run creates gets a GUID id, as a REST create does, and an id in the values is ignored.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRecordsCreateTest extends TestCase
{
    private const USER_ID = 'test-user-wfrecords';
    private const PROJECT_ID = 'unit-wfrecords-project-1';

    public static function setUpBeforeClass(): void
    {
        AgentTestFixtures::ensureHumanUser(self::USER_ID, 'wfrecords@gaia.test');
        AgentTestFixtures::ensureProject(self::PROJECT_ID, self::USER_ID);
    }

    public static function tearDownAfterClass(): void
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute('DELETE FROM comments WHERE "relatedId" = ?', [self::PROJECT_ID]);
        $db->execute('DELETE FROM issues WHERE "projectId" = ?', [self::PROJECT_ID]);
        AgentTestFixtures::deleteProject(self::PROJECT_ID);
        AgentTestFixtures::deleteUser(self::USER_ID);
    }

    public function testACreatedCommentGetsAGuidId(): void
    {
        $comment = (new WorkflowRecords())->create('Comment', [
            'comment' => 'From a run',
            'relatedTo' => 'issues',
            'relatedId' => self::PROJECT_ID,
        ], self::USER_ID);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{32,}$/i', (string) $comment->id);
        $this->assertNotNull(Comment::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => $comment->id]]));
    }

    public function testACreatedIssueGetsAGuidId(): void
    {
        $issue = (new WorkflowRecords())->create('Issue', [
            'subject' => 'From a webhook',
            'priority' => 'medium',
            'projectShortcode' => 'WFR',
            'projectId' => self::PROJECT_ID,
            'typeId' => (string) Issuetype::findFirst("deleted = 0 AND (projectId IS NULL OR projectId = '')")->id,
            'assignee' => self::USER_ID,
            'owner' => self::USER_ID,
            'reportedUser' => self::USER_ID,
        ], self::USER_ID);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{32,}$/i', (string) $issue->id);
        $this->assertNotNull(Issue::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => $issue->id]]));
    }

    public function testAnIdInTheValuesIsIgnored(): void
    {
        $comment = (new WorkflowRecords())->create('Comment', [
            'id' => 'unit-wfrecords-comment',
            'comment' => 'Named',
            'relatedTo' => 'issues',
            'relatedId' => self::PROJECT_ID,
        ], self::USER_ID);

        $this->assertNotSame('unit-wfrecords-comment', (string) $comment->id);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{32,}$/i', (string) $comment->id);
    }
}
