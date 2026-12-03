<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\docversionstateBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docversionstateBehavior: the doc must exist in the submitted
 * project, byteSize follows the state, a locked doc takes no new snapshot and
 * a snapshot is never updated.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionstateBehaviorTest extends TestCase
{
    /**
     * A valid snapshot is accepted and gets a byteSize that is the state length,
     * whatever the request sent.
     *
     * @return void
     */
    public function testCreateSetsByteSize()
    {
        $model = $this->model('SGVsbG8=');
        $model->byteSize = 999;

        $this->assertTrue($this->behavior($this->doc('project-1', 0))->notify('beforeValidationOnCreate', $model));
        $this->assertSame(8, $model->byteSize);
    }

    /**
     * An unknown doc cancels the save with a message on docId.
     *
     * @return void
     */
    public function testCreateRejectsAnUnknownDoc()
    {
        $model = $this->model('x', 'docId', 'same project');

        $this->assertFalse($this->behavior(null)->notify('beforeValidationOnCreate', $model));
    }

    /**
     * A locked doc takes no new snapshot (D-005).
     *
     * @return void
     */
    public function testCreateIsRefusedWhileTheDocIsLocked()
    {
        $model = $this->model('x', 'docId', 'locked');

        $this->assertFalse($this->behavior($this->doc('project-1', 1))->notify('beforeValidationOnCreate', $model));
    }

    /**
     * A state that is not a string is rejected.
     *
     * @return void
     */
    public function testCreateRejectsANonStringState()
    {
        $this->assertFalse(
            $this->behavior($this->doc('project-1', 0))->notify('beforeValidationOnCreate', $this->model(['x'], 'state', 'must be a string'))
        );
    }

    /**
     * A snapshot is immutable: any update is refused.
     *
     * @return void
     */
    public function testUpdateIsRefused()
    {
        $model = $this->model('x', 'id', 'cannot be changed');

        $this->assertFalse($this->behavior(null)->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @param  object|null $doc The doc findDoc returns
     * @return docversionstateBehavior
     */
    private function behavior($doc)
    {
        $behavior = $this->getMockBuilder(docversionstateBehavior::class)
            ->onlyMethods(['findDoc'])
            ->getMock();
        $behavior->method('findDoc')->willReturn($doc);
        return $behavior;
    }

    /**
     * @param  string $projectId
     * @param  mixed  $locked
     * @return object
     */
    private function doc($projectId, $locked)
    {
        return (object) ['projectId' => $projectId, 'locked' => $locked];
    }

    /**
     * @param  mixed       $state
     * @param  string|null $field   The field the expected message is on
     * @param  string      $text    Text the expected message contains
     * @return ModelInterface
     */
    private function model($state, $field = null, $text = '')
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)->getMockForAbstractClass();
        if ($field !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($field, $text) {
                    return $message->getField() === $field && str_contains($message->getMessage(), $text);
                })
            );
        }
        $model->docId = 'doc-1';
        $model->projectId = 'project-1';
        $model->state = $state;
        return $model;
    }
}
