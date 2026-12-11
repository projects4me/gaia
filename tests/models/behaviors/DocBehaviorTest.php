<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\docBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docBehavior: only the stored owner or a user who may update
 * projects may lock or unlock a doc.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocBehaviorTest extends TestCase
{
    /**
     * The owner may lock the doc.
     *
     * @return void
     */
    public function testOwnerMayLock()
    {
        $behavior = $this->behavior('owner-1', false);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $this->model(false, '1')));
    }

    /**
     * A user who may update projects may unlock another user's doc.
     *
     * @return void
     */
    public function testProjectAdminMayUnlock()
    {
        $behavior = $this->behavior('admin-1', true);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $this->model(true, false)));
    }

    /**
     * Another editor cannot change the lock.
     *
     * @return void
     */
    public function testOtherEditorCannotChangeTheLock()
    {
        $behavior = $this->behavior('editor-1', false);
        $model = $this->model('t', '0');
        $model->expects($this->once())->method('appendMessage');

        $this->assertFalse($behavior->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * Making oneself the owner in the same save does not let an editor change
     * the lock: the stored owner counts.
     *
     * @return void
     */
    public function testTheStoredOwnerCounts()
    {
        $behavior = $this->behavior('editor-1', false);
        $model = $this->model(false, true);
        $model->ownerId = 'editor-1';

        $this->assertFalse($behavior->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * Another editor cannot take the doc over, so it cannot change the lock
     * in a later save either.
     *
     * @return void
     */
    public function testOtherEditorCannotChangeTheOwner()
    {
        $behavior = $this->behavior('editor-1', false);
        $model = $this->model(false, false);
        $model->ownerId = 'editor-1';
        $model->expects($this->once())->method('appendMessage');

        $this->assertFalse($behavior->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * The owner, or a user who may update projects, may hand the doc over.
     *
     * @return void
     */
    public function testOwnerOrProjectAdminMayChangeTheOwner()
    {
        $model = $this->model(false, false);
        $model->ownerId = 'editor-1';

        $this->assertTrue($this->behavior('owner-1', false)->notify('beforeValidationOnUpdate', $model));
        $this->assertTrue($this->behavior('admin-1', true)->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * Other changes, or the same lock in another spelling, are not checked.
     *
     * @return void
     */
    public function testAnUnchangedLockIsNotChecked()
    {
        $behavior = $this->behavior('editor-1', false);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $this->model(true, 'true')));
        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $this->model('f', 0)));
    }

    /**
     * Each of the four AI modes is accepted.
     *
     * @return void
     */
    public function testEveryAiModeIsAccepted()
    {
        $behavior = $this->behavior('owner-1', false);

        foreach (['off', 'asked', 'mine', 'everywhere'] as $mode) {
            $model = $this->model(false, false);
            $model->aiMode = $mode;
            $this->assertTrue($behavior->notify('beforeValidation', $model), $mode);
        }
    }

    /**
     * A value that is not one of the modes is refused, with a message on aiMode.
     *
     * @return void
     */
    public function testAnInvalidAiModeIsRefused()
    {
        $behavior = $this->behavior('owner-1', false);
        $model = $this->model(false, false);
        $model->aiMode = 'sometimes';
        $model->expects($this->once())->method('appendMessage');

        $this->assertFalse($behavior->notify('beforeValidation', $model));
    }

    /**
     * A new doc sent without a mode becomes `asked`.
     *
     * @return void
     */
    public function testANewDocDefaultsToAsked()
    {
        $behavior = $this->behavior('owner-1', false);
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        $model->method('getSnapshotData')->willReturn([]);

        $this->assertTrue($behavior->notify('beforeValidation', $model));
        $this->assertSame('asked', $model->aiMode);
    }

    /**
     * An existing doc cannot have its mode emptied.
     *
     * @return void
     */
    public function testAnExistingDocCannotLoseItsAiMode()
    {
        $behavior = $this->behavior('owner-1', false);
        $model = $this->model(false, false);
        $model->aiMode = '';
        $model->expects($this->once())->method('appendMessage');

        $this->assertFalse($behavior->notify('beforeValidation', $model));
    }

    /**
     * Proactive limits over 0 are accepted, and an empty one is stored as null (the default).
     *
     * @return void
     */
    public function testValidProactiveLimitsAreAccepted()
    {
        $behavior = $this->behavior('owner-1', false);
        $model = $this->model(false, false);
        $model->aiMode = 'mine';
        $model->aiOpenPerPerson = 3;
        $model->aiExpiryMinutes = '60';
        $model->aiDailyBudgetUsd = '';

        $this->assertTrue($behavior->notify('beforeValidation', $model));
        $this->assertNull($model->aiDailyBudgetUsd);

        $model->aiDailyBudgetUsd = 0.25;
        $this->assertTrue($behavior->notify('beforeValidation', $model));
    }

    /**
     * A limit of 0 or below, a fraction where a whole number is needed, or a non-number is refused on that field.
     *
     * @dataProvider invalidLimits
     * @param  string $field
     * @param  mixed  $value
     * @return void
     */
    public function testAnInvalidProactiveLimitIsRefused($field, $value)
    {
        $behavior = $this->behavior('owner-1', false);
        $model = $this->model(false, false);
        $model->aiMode = 'mine';
        $model->$field = $value;
        $model->expects($this->once())->method('appendMessage')->with($this->callback(function ($message) use ($field) {
            return $message->getField() === $field;
        }));

        $this->assertFalse($behavior->notify('beforeValidation', $model));
    }

    /**
     * @return array
     */
    public static function invalidLimits()
    {
        return [
            'open zero' => ['aiOpenPerPerson', 0],
            'open negative' => ['aiOpenPerPerson', -2],
            'open fraction' => ['aiOpenPerPerson', '1.5'],
            'expiry zero' => ['aiExpiryMinutes', '0'],
            'expiry text' => ['aiExpiryMinutes', 'soon'],
            'expiry over integer' => ['aiExpiryMinutes', '2147483648'],
            'budget zero' => ['aiDailyBudgetUsd', 0.0],
            'budget negative' => ['aiDailyBudgetUsd', '-1'],
            'budget bool' => ['aiDailyBudgetUsd', true],
        ];
    }

    /**
     * @param  string $userId
     * @param  bool   $mayUpdateProjects
     * @return docBehavior
     */
    private function behavior($userId, $mayUpdateProjects)
    {
        $behavior = $this->getMockBuilder(docBehavior::class)
            ->onlyMethods(['currentUserId', 'mayUpdateProjects'])
            ->getMock();
        $behavior->method('currentUserId')->willReturn($userId);
        $behavior->method('mayUpdateProjects')->willReturn($mayUpdateProjects);
        return $behavior;
    }

    /**
     * @param  mixed $storedLocked
     * @param  mixed $locked
     * @return ModelInterface
     */
    private function model($storedLocked, $locked)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        $model->ownerId = 'owner-1';
        $model->locked = $locked;
        $model->method('getSnapshotData')->willReturn(['ownerId' => 'owner-1', 'locked' => $storedLocked]);
        return $model;
    }
}
