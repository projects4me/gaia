<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\docaioptoutBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docaioptoutBehavior: the user is always the current user, the project comes from the doc, a second
 * active opt-out is refused, only the owner deletes, and opting out again after opting back in works.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocaioptoutBehaviorTest extends TestCase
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
     * @return void
     */
    public function testOptOutTakesTheUserAndProjectFromTheCurrentUserAndTheDoc()
    {
        $model = $this->model([]);

        $this->assertTrue($this->create($model));
        $this->assertSame('user-1', $model->userId);
        $this->assertSame('project-1', $model->projectId);
    }

    /**
     * @return void
     */
    public function testOptOutNamingTheCurrentUserIsAccepted()
    {
        $this->assertTrue($this->create($this->model(['userId' => 'user-1'])));
    }

    /**
     * @return void
     */
    public function testOptOutForAnotherUserIsRefused()
    {
        $this->assertFalse($this->create($this->model(['userId' => 'user-2'], 'userId')));
    }

    /**
     * @return void
     */
    public function testOptOutOnAMissingDocIsRefused()
    {
        $this->assertFalse($this->create($this->model([], 'docId'), ['doc' => null]));
    }

    /**
     * @return void
     */
    public function testOptOutNamingAnotherProjectIsRefused()
    {
        $this->assertFalse($this->create($this->model(['projectId' => 'project-2'], 'projectId')));
    }

    /**
     * @return void
     */
    public function testASecondActiveOptOutIsRefused()
    {
        $active = (object) ['id' => 'optout-1'];

        $this->assertFalse($this->create($this->model([], 'already opted out'), ['active' => $active]));
    }

    /**
     * No active row (the earlier one was soft-deleted) means opting out again works.
     *
     * @return void
     */
    public function testOptingOutAgainAfterOptingBackInWorks()
    {
        $this->assertTrue($this->create($this->model([]), ['active' => null]));
    }

    /**
     * @return void
     */
    public function testDeleteByTheOwnerIsAllowed()
    {
        $this->assertTrue($this->behavior([])->notify('beforeDelete', $this->model(['userId' => 'user-1'])));
    }

    /**
     * @return void
     */
    public function testDeleteByAnotherUserIsRefused()
    {
        $model = $this->model(['userId' => 'user-2'], 'userId');

        $this->assertFalse($this->behavior([])->notify('beforeDelete', $model));
    }

    /**
     * @return void
     */
    public function testAnUpdateOtherThanTheSoftDeleteIsRefused()
    {
        $model = $this->model(['userId' => 'user-1'], 'id');

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @return void
     */
    public function testTheSoftDeleteWriteIsAllowed()
    {
        $model = $this->model(['userId' => 'user-1', 'isDeleting' => true]);

        $this->assertTrue($this->behavior([])->notify('beforeValidationOnUpdate', $model));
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
     * @param  array $found
     * @return docaioptoutBehavior
     */
    private function behavior(array $found)
    {
        $found += [
            'doc' => (object) ['id' => 'doc-1', 'projectId' => 'project-1'],
            'active' => null,
        ];
        $behavior = $this->getMockBuilder(docaioptoutBehavior::class)
            ->onlyMethods(['findDoc', 'activeRow'])
            ->getMock();
        $behavior->method('findDoc')->willReturn($found['doc']);
        $behavior->method('activeRow')->willReturn($found['active']);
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
}
