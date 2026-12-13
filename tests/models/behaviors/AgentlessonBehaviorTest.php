<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\AgentMemory\AgentLessonRules;
use Gaia\MVC\Models\Behaviors\agentlessonBehavior;
use PHPUnit\Framework\TestCase;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for agentlessonBehavior: it hands each write to AgentLessonRules, turns a problem into a message that
 * cancels the save, and lets a soft delete through.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentlessonBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testAProblemCancelsTheSaveWithAMessageOnTheField()
    {
        $model = $this->model();
        $model->expects($this->once())->method('appendMessage');

        $this->assertFalse($this->notify('beforeValidationOnCreate', $model, ["kind", "bad"]));
    }

    /**
     * @return void
     */
    public function testNoProblemLetsTheSaveGo()
    {
        $this->assertTrue($this->notify('beforeValidationOnCreate', $this->model(), null));
        $this->assertTrue($this->notify('beforeValidationOnUpdate', $this->model(), null));
    }

    /**
     * People delete a state, which saves as an update with isDeleting: the update rules do not run.
     *
     * @return void
     */
    public function testASoftDeleteSkipsTheUpdateRules()
    {
        $model = $this->model();
        $model->isDeleting = true;

        $this->assertTrue($this->notify('beforeValidationOnUpdate', $model, ["text", "would refuse"]));
    }

    /**
     * @param  string         $event
     * @param  ModelInterface $model
     * @param  array|null     $problem what the rules answer
     * @return mixed
     */
    private function notify($event, $model, $problem)
    {
        $rules = new class ($problem) extends AgentLessonRules {
            private $problem;

            public function __construct($problem)
            {
                $this->problem = $problem;
            }

            public function checkCreate($lesson, $writerId)
            {
                return $this->problem;
            }

            public function checkUpdate($lesson, array $snapshot, $writerId)
            {
                return $this->problem;
            }
        };
        $behavior = new class ($rules) extends agentlessonBehavior {
            private $stub;

            public function __construct($stub)
            {
                $this->stub = $stub;
            }

            protected function rules()
            {
                return $this->stub;
            }
        };

        return $behavior->notify($event, $model);
    }

    /**
     * @return ModelInterface
     */
    private function model()
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        $model->method('getSnapshotData')->willReturn([]);

        return $model;
    }
}
