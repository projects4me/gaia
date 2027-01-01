<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\WorkflowRecords;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\MVC\Models\Issue;
use Gaia\MVC\Models\Issuetype;
use Gaia\Tests\Libraries\Security\AgentTestFixtures;
use PHPUnit\Framework\TestCase;

/**
 * A workflow write of an issue goes through IssueLookupRules: a refused value fails the step with the rule's message
 * and stores nothing, defaults fill the priority and status, a priority label is stored as its key (Workflows D-024).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRecordsLookupRulesTest extends TestCase
{
    private const USER_ID = 'test-user-wflookup';
    private const PROJECT_ID = 'unit-wflookup-project-1';
    private const OTHER_PROJECT_ID = 'unit-wflookup-project-2';

    public static function setUpBeforeClass(): void
    {
        AgentTestFixtures::ensureHumanUser(self::USER_ID, 'wflookup@gaia.test');
        AgentTestFixtures::ensureProject(self::PROJECT_ID, self::USER_ID);
        AgentTestFixtures::ensureProject(self::OTHER_PROJECT_ID, self::USER_ID);
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute(
            'INSERT INTO milestones (id, name, "projectId", deleted, "createdUser", "createdUserName", "dateCreated", "modifiedUser", "modifiedUserName", "dateModified", status, "milestoneType") VALUES (?, ?, ?, 0, ?, ?, NOW(), ?, ?, NOW(), ?, ?)',
            ['unit-wflookup-ms-other', 'Other', self::OTHER_PROJECT_ID, self::USER_ID, 'wflookup', self::USER_ID, 'wflookup', 'planned', 'release']
        );
    }

    public static function tearDownAfterClass(): void
    {
        $db = \Phalcon\Di\Di::getDefault()->get('db');
        $db->execute('DELETE FROM milestones WHERE id = ?', ['unit-wflookup-ms-other']);
        $db->execute('DELETE FROM issues WHERE "projectId" IN (?, ?)', [self::PROJECT_ID, self::OTHER_PROJECT_ID]);
        AgentTestFixtures::deleteProject(self::OTHER_PROJECT_ID);
        AgentTestFixtures::deleteProject(self::PROJECT_ID);
        AgentTestFixtures::deleteUser(self::USER_ID);
    }

    public function testAnUnknownPriorityFailsTheCreateWithTheRulesMessageAndStoresNothing(): void
    {
        try {
            (new WorkflowRecords())->create('Issue', $this->values(['subject' => 'Refused', 'priority' => 'Urgent']), self::USER_ID);
            $this->fail('The step should fail.');
        } catch (WorkflowStepException $e) {
            $this->assertStringStartsWith('Could not create the Issue: Priority "Urgent" is not one of', $e->getMessage());
        }
        $this->assertNull(Issue::findFirst(['conditions' => 'subject = :s:', 'bind' => ['s' => 'Refused']]));
    }

    public function testALabelIsStoredAsItsKeyAndAnIssueWithoutPriorityOrStatusGetsTheDefaults(): void
    {
        $labelled = (new WorkflowRecords())->create('Issue', $this->values(['subject' => 'Labelled', 'priority' => 'Medium']), self::USER_ID);
        $this->assertSame('medium', $labelled->priority);

        $plain = (new WorkflowRecords())->create('Issue', $this->values(['subject' => 'Plain']), self::USER_ID);
        $this->assertSame('medium', $plain->priority);
        $this->assertNotEmpty($plain->statusId);
        $this->assertNotEmpty($plain->status);
    }

    public function testAnUnknownStatusFailsTheCreate(): void
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('Status "Nope" is not a status of this project.');
        (new WorkflowRecords())->create('Issue', $this->values(['subject' => 'Bad status', 'statusId' => 'Nope']), self::USER_ID);
    }

    public function testSettingAnUnknownPriorityOrAnotherProjectsMilestoneFailsTheUpdate(): void
    {
        $records = new WorkflowRecords();
        $issue = $records->create('Issue', $this->values(['subject' => 'To update']), self::USER_ID);

        try {
            $records->update($issue, ['priority' => 'Urgent'], self::USER_ID);
            $this->fail('The priority should be refused.');
        } catch (WorkflowStepException $e) {
            $this->assertStringStartsWith('Could not update the Issue: Priority "Urgent" is not one of', $e->getMessage());
        }

        $issue = Issue::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => $issue->id]]);
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('Milestone "unit-wflookup-ms-other" is not a milestone of this project.');
        $records->update($issue, ['milestoneId' => 'unit-wflookup-ms-other'], self::USER_ID);
    }

    /**
     * @param  array $values
     * @return array
     */
    private function values(array $values): array
    {
        return $values + [
            'projectShortcode' => 'WFL',
            'projectId' => self::PROJECT_ID,
            'typeId' => (string) Issuetype::findFirst("deleted = 0 AND (projectId IS NULL OR projectId = '')")->id,
            'assignee' => self::USER_ID,
            'owner' => self::USER_ID,
            'reportedUser' => self::USER_ID,
        ];
    }
}
