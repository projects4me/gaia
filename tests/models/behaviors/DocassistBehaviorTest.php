<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\Libraries\Docs\DocassistLimits;
use Gaia\Libraries\Docs\DocassistRunPolicy;
use Gaia\MVC\Models\Behaviors\docassistBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docassistBehavior: the create checks (doc, lock, AI switch, agent copied from Projectai) and the
 * update rules (acting agent only, fixed fields, forward-only status, closed rows).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistBehaviorTest extends TestCase
{
    /**
     * @var mixed
     */
    private $previousUser;

    /**
     * The user the limits were checked for, by the last create.
     *
     * @var string|null
     */
    private $lastLimitsUser;

    /**
     * Whether the last create's limits check counted the rates.
     *
     * @var bool|null
     */
    private $lastLimitsRated;

    /**
     * The doc the last create's limits check got for its daily budget (null for ask and review).
     *
     * @var object|null
     */
    private $lastLimitsDoc;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        global $currentUser;
        $this->previousUser = $currentUser ?? null;
        $currentUser = (object) ['id' => 'user-1', 'name' => 'Ann'];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        global $currentUser;
        $currentUser = $this->previousUser;
    }

    /**
     * @return void
     */
    public function testAskOnAnOpenDocWithAiEnabledIsQueuedWithTheAgentFromProjectai()
    {
        $model = $this->model(['kind' => 'ask', 'prompt' => 'Why?']);

        $this->assertTrue($this->create($model));
        $this->assertSame('queued', $model->status);
        $this->assertSame('project-1', $model->projectId);
        $this->assertSame('user-1', $model->requestedBy);
        $this->assertSame('agent-1', $model->agentId);
        $this->assertSame('agent-user-1', $model->agentUserId);
    }

    /**
     * @return void
     */
    public function testARequestOverALimitIsSavedAsRejectedWithTheReason()
    {
        $model = $this->model(['kind' => 'ask', 'prompt' => 'Why?']);

        $this->assertTrue($this->create($model, ['hit' => ['reason' => 'project_rate', 'limit' => 5]]));
        $this->assertSame('rejected', $model->status);
        $this->assertSame('project_rate', $model->reason);
        $this->assertNotEmpty($model->dateFinished);
        $this->assertSame(['reason' => 'project_rate', 'limit' => 5], $model->limitHit);
        $this->assertSame('user-1', $this->lastLimitsUser);
    }

    /**
     * @return void
     */
    public function testAReasonInThePayloadIsClearedWhenNoLimitIsHit()
    {
        $model = $this->model(['kind' => 'ask', 'prompt' => 'Why?', 'reason' => 'user_rate']);

        $this->assertTrue($this->create($model));
        $this->assertSame('queued', $model->status);
        $this->assertNull($model->reason);
        $this->assertNull($model->dateFinished);
    }

    /**
     * @return void
     */
    public function testAgentStatusAndProjectInThePayloadAreOverwritten()
    {
        $model = $this->model([
            'kind' => 'review', 'projectId' => 'project-1', 'agentId' => 'evil', 'agentUserId' => 'evil-user',
            'requestedBy' => 'someone', 'status' => 'done', 'inputTokens' => 5,
        ]);

        $this->assertTrue($this->create($model));
        $this->assertSame('project-1', $model->projectId);
        $this->assertSame('agent-1', $model->agentId);
        $this->assertSame('agent-user-1', $model->agentUserId);
        $this->assertSame('user-1', $model->requestedBy);
        $this->assertSame('queued', $model->status);
        $this->assertNull($model->inputTokens);
    }

    /**
     * @return void
     */
    public function testTheDocsModeIsCopiedAndThePayloadsIgnored()
    {
        $model = $this->model(['kind' => 'ask', 'prompt' => 'Why?', 'aiMode' => 'everywhere']);
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'mine']];

        $this->assertTrue($this->create($model, $found));
        $this->assertSame('mine', $model->aiMode);
    }

    /**
     * @return void
     */
    public function testADocWithoutAModeIsLoggedAsAsked()
    {
        $model = $this->model(['kind' => 'review']);

        $this->assertTrue($this->create($model));
        $this->assertSame('asked', $model->aiMode);
        $this->assertTrue($this->lastLimitsRated);
    }

    /**
     * @return void
     */
    public function testAskIsRefusedWhenTheDocsModeIsOff()
    {
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'off']];

        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => 'Why?'], 'ai_mode_off'), $found));
    }

    /**
     * @return void
     */
    public function testTheAgentLogsAProactiveRunThatStartsRunningAndCountsOnlyForTheBudget()
    {
        global $currentUser;
        $currentUser = (object) ['id' => 'agent-user-1', 'name' => 'Clio'];
        $model = $this->model(['kind' => 'proactive', 'requestedBy' => 'user-2']);
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'everywhere']];

        $this->assertTrue($this->create($model, $found));
        $this->assertSame('running', $model->status);
        $this->assertSame('user-2', $model->requestedBy);
        $this->assertSame('everywhere', $model->aiMode);
        $this->assertSame('agent-user-1', $model->agentUserId);
        $this->assertSame('user-2', $this->lastLimitsUser);
        $this->assertFalse($this->lastLimitsRated);
        $this->assertSame($found['doc'], $this->lastLimitsDoc);
    }

    /**
     * A proactive run over its doc's daily budget is saved as rejected with doc_budget.
     *
     * @return void
     */
    public function testAProactiveRunOverTheDocBudgetIsSavedAsRejected()
    {
        global $currentUser;
        $currentUser = (object) ['id' => 'agent-user-1', 'name' => 'Clio'];
        $model = $this->model(['kind' => 'proactive', 'requestedBy' => 'user-2']);
        $found = [
            'doc' => (object) ['id' => 'doc-1', 'projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'mine', 'aiDailyBudgetUsd' => 1.0],
            'hit' => ['reason' => 'doc_budget', 'limit' => 1.0],
        ];

        $this->assertTrue($this->create($model, $found));
        $this->assertSame('rejected', $model->status);
        $this->assertSame('doc_budget', $model->reason);
    }

    /**
     * An ask is not checked against the doc's daily proactive budget.
     *
     * @return void
     */
    public function testAnAskIsNotCheckedAgainstTheDocBudget()
    {
        $model = $this->model(['kind' => 'ask', 'prompt' => 'Shorter?']);
        $found = ['doc' => (object) ['id' => 'doc-1', 'projectId' => 'project-1', 'locked' => 0, 'aiDailyBudgetUsd' => 1.0]];

        $this->assertTrue($this->create($model, $found));
        $this->assertTrue($this->lastLimitsRated);
        $this->assertNull($this->lastLimitsDoc);
    }

    /**
     * @return void
     */
    public function testAProactiveRunOverTheBudgetIsSavedAsRejected()
    {
        global $currentUser;
        $currentUser = (object) ['id' => 'agent-user-1', 'name' => 'Clio'];
        $model = $this->model(['kind' => 'proactive', 'requestedBy' => 'user-2']);
        $found = [
            'doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'mine'],
            'hit' => ['reason' => 'user_budget', 'limit' => 1.0],
        ];

        $this->assertTrue($this->create($model, $found));
        $this->assertSame('rejected', $model->status);
        $this->assertSame('user_budget', $model->reason);
    }

    /**
     * @return void
     */
    public function testAProactiveRunTheModeDoesNotAllowIsRefused()
    {
        global $currentUser;
        $currentUser = (object) ['id' => 'agent-user-1', 'name' => 'Clio'];

        $this->assertFalse($this->create($this->model(['kind' => 'proactive', 'requestedBy' => 'user-2'], 'ai_mode:')));
    }

    /**
     * @return void
     */
    public function testAPersonCannotLogAProactiveRun()
    {
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'everywhere']];

        $this->assertFalse($this->create($this->model(['kind' => 'proactive', 'requestedBy' => 'user-1'], 'kind'), $found));
    }

    /**
     * @return void
     */
    public function testAnOptedOutTriggerIsRefused()
    {
        global $currentUser;
        $currentUser = (object) ['id' => 'agent-user-1', 'name' => 'Clio'];
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 0, 'aiMode' => 'mine'], 'optedOut' => true];

        $this->assertFalse($this->create($this->model(['kind' => 'proactive', 'requestedBy' => 'user-2'], 'opted_out'), $found));
    }

    /**
     * @return void
     */
    public function testTheModeCannotChangeOnUpdate()
    {
        $this->assertFalse($this->update($this->stored(['status' => 'sent', 'aiMode' => 'off'], 'aiMode'), 'agent-user-1'));
    }

    /**
     * @return void
     */
    public function testPayloadProjectOfAnotherProjectIsRefused()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'review', 'projectId' => 'other'])));
    }

    /**
     * @return void
     */
    public function testLockedDocIsRefused()
    {
        $found = ['doc' => (object) ['projectId' => 'project-1', 'locked' => 1]];

        $this->assertFalse($this->create($this->model(['kind' => 'review'], 'locked'), $found));
    }

    /**
     * @return void
     */
    public function testMissingDocIsRefused()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'review'], 'docId'), ['doc' => null]));
    }

    /**
     * @return void
     */
    public function testAiDisabledIsRefused()
    {
        $off = ['settings' => (object) ['enabled' => 0, 'agentId' => 'agent-1']];

        $this->assertFalse($this->create($this->model(['kind' => 'review'], 'ai_disabled'), $off));
        $this->assertFalse($this->create($this->model(['kind' => 'review'], 'ai_disabled'), ['settings' => null]));
    }

    /**
     * @return void
     */
    public function testAskNeedsAPromptButReviewDoesNot()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'ask'], 'prompt')));
        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => '  '], 'prompt')));
        $this->assertTrue($this->create($this->model(['kind' => 'review'])));
    }

    /**
     * @return void
     */
    public function testPromptIsLimitedTo4000Characters()
    {
        $this->assertTrue($this->create($this->model(['kind' => 'ask', 'prompt' => str_repeat('a', 4000)])));
        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => str_repeat('a', 4001)], 'prompt')));
    }

    /**
     * @return void
     */
    public function testBlockIdsAreValidatedAndStoredAsJson()
    {
        $ids = ['abc123def456', 'zyx987wvu654'];
        $model = $this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => $ids]);
        $this->assertTrue($this->create($model));
        $this->assertSame(json_encode($ids), $model->blockIds);

        $model = $this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => json_encode($ids)]);
        $this->assertTrue($this->create($model));
        $this->assertSame(json_encode($ids), $model->blockIds);

        $model = $this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => []]);
        $this->assertTrue($this->create($model));
        $this->assertNull($model->blockIds);

        $fifty = array_map(fn ($i) => sprintf('%012d', $i), range(1, 50));
        $this->assertTrue($this->create($this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => $fifty])));
    }

    /**
     * @return void
     */
    public function testBadBlockIdsAreRefused()
    {
        $fiftyOne = array_map(fn ($i) => sprintf('%012d', $i), range(1, 51));
        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => $fiftyOne], 'blockIds')));
        foreach (['ABC123DEF456', 'short', 'abc123def4567', 12, null] as $bad) {
            $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => [$bad]], 'blockIds')));
        }
        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => 'nope'], 'blockIds')));
        $this->assertFalse($this->create($this->model(['kind' => 'ask', 'prompt' => 'p', 'blockIds' => ['a' => 'abc123def456']], 'blockIds')));
        $this->assertFalse($this->create($this->model(['kind' => 'review', 'blockIds' => ['abc123def456']], 'blockIds')));
    }

    /**
     * @return void
     */
    public function testUnknownKindIsRefused()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'chat'], 'kind')));
    }

    /**
     * @return void
     */
    public function testAgentUserMayMoveForwardAndRecordUsage()
    {
        $model = $this->stored(['status' => 'running', 'inputTokens' => 10, 'outputTokens' => '20', 'costUsd' => '0.5']);

        $this->assertTrue($this->update($model, 'agent-user-1'));
        $this->assertSame(20, $model->outputTokens);
        $this->assertSame(0.5, $model->costUsd);
    }

    /**
     * @return void
     */
    public function testClosingStampsDateFinished()
    {
        $model = $this->stored(['status' => 'done']);

        $this->assertTrue($this->update($model, 'agent-user-1'));
        $this->assertNotEmpty($model->dateFinished);
    }

    /**
     * @return void
     */
    public function testAnotherUserCannotUpdate()
    {
        $this->assertFalse($this->update($this->stored(['status' => 'running'], 'agentUserId'), 'user-1'));
    }

    /**
     * @return void
     */
    public function testFieldsOutsideStatusReasonAndUsageCannotChange()
    {
        $this->assertFalse($this->update($this->stored(['prompt' => 'changed'], 'prompt'), 'agent-user-1'));
        $this->assertFalse($this->update($this->stored(['agentId' => 'agent-2'], 'agentId'), 'agent-user-1'));
        $this->assertFalse($this->update($this->stored(['requestedBy' => 'user-2'], 'requestedBy'), 'agent-user-1'));
    }

    /**
     * @return void
     */
    public function testStatusCannotMoveBackward()
    {
        $this->assertFalse($this->update($this->stored(['status' => 'queued'], 'status', 'running'), 'agent-user-1'));
        $this->assertFalse($this->update($this->stored(['status' => 'queued'], 'status', 'sent'), 'agent-user-1'));
    }

    /**
     * @return void
     */
    public function testClosedAndRejectedRowsCannotChange()
    {
        foreach (['done', 'failed', 'stopped', 'rejected'] as $closed) {
            $model = $this->stored(['status' => 'running'], 'status', $closed);
            $this->assertFalse($this->update($model, 'agent-user-1'), $closed);
        }
    }

    /**
     * @return void
     */
    public function testNegativeUsageAndLongReasonAreRefused()
    {
        $this->assertFalse($this->update($this->stored(['inputTokens' => -1], 'inputTokens'), 'agent-user-1'));
        $this->assertFalse($this->update($this->stored(['costUsd' => -0.1], 'costUsd'), 'agent-user-1'));
        $this->assertFalse($this->update($this->stored(['reason' => str_repeat('r', 51)], 'reason'), 'agent-user-1'));
    }

    /**
     * @param  ModelInterface $model
     * @param  array          $found
     * @return bool
     */
    private function create($model, array $found = [])
    {
        return $this->behavior($found)->notify('beforeValidationOnCreate', $model);
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $userId
     * @return bool
     */
    private function update($model, $userId)
    {
        global $currentUser;
        $currentUser = (object) ['id' => $userId, 'name' => 'Acting'];
        return $this->behavior([])->notify('beforeValidationOnUpdate', $model);
    }

    /**
     * @param  array $found
     * @return docassistBehavior
     */
    private function behavior(array $found)
    {
        $found += [
            'doc' => (object) ['projectId' => 'project-1', 'locked' => 0],
            'settings' => (object) ['enabled' => 1, 'agentId' => 'agent-1'],
            'agent' => (object) ['id' => 'agent-1', 'userId' => 'agent-user-1'],
            'hit' => null,
            'member' => true,
            'optedOut' => false,
        ];
        $limits = $this->createMock(DocassistLimits::class);
        $limits->method('check')->willReturnCallback(function ($settings, $userId, $now, $rated = true, $doc = null) use ($found) {
            $this->lastLimitsUser = $userId;
            $this->lastLimitsRated = $rated;
            $this->lastLimitsDoc = $doc;
            return $found['hit'];
        });
        $behavior = $this->getMockBuilder(docassistBehavior::class)
            ->onlyMethods(['findDoc', 'findProjectai', 'findAgent', 'limits', 'runPolicy'])
            ->getMock();
        $policy = $this->getMockBuilder(DocassistRunPolicy::class)
            ->onlyMethods(['isMember', 'hasOptedOut'])
            ->getMock();
        $policy->method('isMember')->willReturn($found['member']);
        $policy->method('hasOptedOut')->willReturn($found['optedOut']);
        $behavior->method('runPolicy')->willReturn($policy);
        $behavior->method('findDoc')->willReturn($found['doc']);
        $behavior->method('findProjectai')->willReturn($found['settings']);
        $behavior->method('findAgent')->willReturn($found['agent']);
        $behavior->method('limits')->willReturn($limits);
        return $behavior;
    }

    /**
     * @param  array       $attributes
     * @param  string|null $expect     Text the one expected message contains (a field name or words); null for none
     * @return ModelInterface
     */
    private function model(array $attributes, $expect = null)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        if ($expect !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($expect) {
                    return $message->getField() === $expect || str_contains($message->getMessage(), $expect);
                })
            );
        }
        $model->docId = 'doc-1';
        foreach ($attributes as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }

    /**
     * A stored row in the given status (default queued), with the attributes applied as the update's changes.
     *
     * @param  array       $changes
     * @param  string|null $expect
     * @param  string|null $storedStatus The stored status, when it is not the default
     * @return ModelInterface
     */
    private function stored(array $changes, $expect = null, $storedStatus = null)
    {
        $snapshot = [
            'docId' => 'doc-1', 'projectId' => 'project-1', 'kind' => 'ask', 'prompt' => 'Why?',
            'requestedBy' => 'user-1', 'agentId' => 'agent-1', 'agentUserId' => 'agent-user-1',
            'createdUser' => 'user-1', 'status' => 'queued', 'aiMode' => 'asked',
        ];
        if ($storedStatus !== null) {
            $snapshot['status'] = $storedStatus;
        }
        $model = $this->model([], $expect);
        foreach ($snapshot as $field => $value) {
            $model->$field = $value;
        }
        foreach ($changes as $field => $value) {
            $model->$field = $value;
        }
        $model->method('getSnapshotData')->willReturn($snapshot);
        return $model;
    }
}
