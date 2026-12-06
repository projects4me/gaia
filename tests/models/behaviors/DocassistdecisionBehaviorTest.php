<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\docassistdecisionBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docassistdecisionBehavior: each outcome, the reason only on a rejected suggestion and only once, a
 * repeated report refused, a request of another doc refused, and a decision on a closed run accepted.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistdecisionBehaviorTest extends TestCase
{
    /**
     * @var mixed
     */
    private $previousUser;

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
     * @return array
     */
    public static function outcomes()
    {
        return [['accepted'], ['edited'], ['rejected'], ['expired']];
    }

    /**
     * @return array
     */
    public static function outcomesWithoutReason()
    {
        return [['accepted'], ['edited'], ['expired']];
    }

    /**
     * @dataProvider outcomes
     * @param  string $outcome
     * @return void
     */
    public function testEachOutcomeIsAccepted($outcome)
    {
        $model = $this->model(['outcome' => $outcome]);

        $this->assertTrue($this->create($model));
        $this->assertSame('project-1', $model->projectId);
    }

    /**
     * @return void
     */
    public function testAnUnknownOutcomeIsRefused()
    {
        $this->assertFalse($this->create($this->model(['outcome' => 'maybe'], 'outcome')));
    }

    /**
     * @return void
     */
    public function testAReasonOnARejectedSuggestionIsAccepted()
    {
        $this->assertTrue($this->create($this->model(['outcome' => 'rejected', 'reason' => 'Not needed'])));
    }

    /**
     * @dataProvider outcomesWithoutReason
     * @param  string $outcome
     * @return void
     */
    public function testAReasonOnAnotherOutcomeIsRefused($outcome)
    {
        $this->assertFalse($this->create($this->model(['outcome' => $outcome, 'reason' => 'Why'], 'reason')));
    }

    /**
     * @return void
     */
    public function testAReasonOverTheLimitIsRefused()
    {
        $reason = str_repeat('a', 501);

        $this->assertFalse($this->create($this->model(['outcome' => 'rejected', 'reason' => $reason], 'reason')));
    }

    /**
     * @return void
     */
    public function testASecondReportForTheSameSuggestionIsRefused()
    {
        $existing = (object) ['id' => 'decision-1'];

        $this->assertFalse($this->create($this->model([], 'already has a recorded decision'), ['existing' => $existing]));
    }

    /**
     * @return void
     */
    public function testARequestOfAnotherDocIsRefused()
    {
        $this->assertFalse($this->create($this->model(['docId' => 'doc-2'], 'docId')));
    }

    /**
     * @return void
     */
    public function testAMissingRequestIsRefused()
    {
        $this->assertFalse($this->create($this->model([], 'docassistId'), ['request' => null]));
    }

    /**
     * @return void
     */
    public function testAnotherProjectIsRefused()
    {
        $this->assertFalse($this->create($this->model(['projectId' => 'project-2'], 'projectId')));
    }

    /**
     * A closed run (done, failed) does not stop a late decision.
     *
     * @return void
     */
    public function testADecisionOnAClosedRunIsAccepted()
    {
        $request = (object) ['id' => 'request-1', 'docId' => 'doc-1', 'projectId' => 'project-1', 'status' => 'done'];

        $this->assertTrue($this->create($this->model([]), ['request' => $request]));
    }

    /**
     * @return void
     */
    public function testAReasonCanBeAddedOnceToARejectedRowByItsCreator()
    {
        $model = $this->row(['reason' => 'Too long'], ['outcome' => 'rejected', 'reason' => null]);

        $this->assertTrue($this->update($model));
    }

    /**
     * @return void
     */
    public function testAReasonAlreadySetCannotBeChanged()
    {
        $model = $this->row(['reason' => 'Other'], ['outcome' => 'rejected', 'reason' => 'First'], 'already set');

        $this->assertFalse($this->update($model));
    }

    /**
     * @return void
     */
    public function testAReasonCannotBeAddedToANonRejectedRow()
    {
        $model = $this->row(['reason' => 'Late'], ['outcome' => 'accepted', 'reason' => null], 'rejected');

        $this->assertFalse($this->update($model));
    }

    /**
     * @return void
     */
    public function testAReasonCannotBeAddedByAnotherUser()
    {
        $model = $this->row(['reason' => 'Mine'], ['outcome' => 'rejected', 'reason' => null, 'createdUser' => 'user-2'], 'createdUser');

        $this->assertFalse($this->update($model));
    }

    /**
     * @return void
     */
    public function testTheOutcomeCannotBeChanged()
    {
        $model = $this->row(['outcome' => 'accepted'], ['outcome' => 'rejected', 'reason' => null], 'outcome');

        $this->assertFalse($this->update($model));
    }

    /**
     * @return void
     */
    public function testAnEmptyReasonIsRefused()
    {
        $model = $this->row(['reason' => '  '], ['outcome' => 'rejected', 'reason' => null], 'reason');

        $this->assertFalse($this->update($model));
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
     * @return bool
     */
    private function update($model)
    {
        return $this->behavior([])->notify('beforeValidationOnUpdate', $model);
    }

    /**
     * @param  array $found
     * @return docassistdecisionBehavior
     */
    private function behavior(array $found)
    {
        $found += [
            'request' => (object) ['id' => 'request-1', 'docId' => 'doc-1', 'projectId' => 'project-1', 'status' => 'running'],
            'existing' => null,
        ];
        $behavior = $this->getMockBuilder(docassistdecisionBehavior::class)
            ->onlyMethods(['findDocassist', 'existingDecision'])
            ->getMock();
        $behavior->method('findDocassist')->willReturn($found['request']);
        $behavior->method('existingDecision')->willReturn($found['existing']);
        return $behavior;
    }

    /**
     * @param  array       $attributes
     * @param  string|null $expect     Text the one expected message contains (a field name or words); null for none
     * @return ModelInterface
     */
    private function model(array $attributes, $expect = null)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)->getMockForAbstractClass();
        $this->expectMessage($model, $expect);
        $model->docassistId = 'request-1';
        $model->docId = 'doc-1';
        $model->suggestionId = 'suggestion-1';
        $model->outcome = 'accepted';
        foreach ($attributes as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }

    /**
     * An existing row as stored (snapshot) with the changes applied on top.
     *
     * @param  array       $changes
     * @param  array       $stored
     * @param  string|null $expect
     * @return ModelInterface
     */
    private function row(array $changes, array $stored, $expect = null)
    {
        $stored += [
            'docassistId' => 'request-1',
            'docId' => 'doc-1',
            'projectId' => 'project-1',
            'suggestionId' => 'suggestion-1',
            'createdUser' => 'user-1',
        ];
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        $this->expectMessage($model, $expect);
        foreach (array_merge($stored, $changes) as $field => $value) {
            $model->$field = $value;
        }
        $model->method('getSnapshotData')->willReturn($stored);
        return $model;
    }

    /**
     * @param  ModelInterface $model
     * @param  string|null    $expect
     * @return void
     */
    private function expectMessage($model, $expect)
    {
        if ($expect !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($expect) {
                    return $message->getField() === $expect || str_contains($message->getMessage(), $expect);
                })
            );
        }
    }
}
