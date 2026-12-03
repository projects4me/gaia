<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\docversionBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for docversionBehavior: the doc checks, every kind rule, the
 * state checks, the byteSize copy and the update refusal.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionBehaviorTest extends TestCase
{
    /**
     * A valid auto version is accepted and its byteSize is the state's.
     *
     * @return void
     */
    public function testAutoVersionCopiesByteSize()
    {
        $model = $this->model(['kind' => 'auto', 'byteSize' => 999]);

        $this->assertTrue($this->create($model));
        $this->assertSame(42, $model->byteSize);
    }

    /**
     * @return void
     */
    public function testUnknownDocIsRejected()
    {
        $model = $this->model(['kind' => 'auto'], 'docId');

        $this->assertFalse($this->create($model, ['doc' => null]));
    }

    /**
     * @return void
     */
    public function testLockedDocIsRefused()
    {
        $model = $this->model(['kind' => 'auto'], 'locked');

        $this->assertFalse($this->create($model, ['doc' => (object) ['locked' => 1]]));
    }

    /**
     * @return void
     */
    public function testUnknownKindIsRejected()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'other'], 'kind')));
        $this->assertFalse($this->create($this->model([], 'kind')));
    }

    /**
     * @return void
     */
    public function testNamedNeedsAName()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'named'], 'name')));
        $this->assertFalse($this->create($this->model(['kind' => 'named', 'name' => '  '], 'name')));
    }

    /**
     * @return void
     */
    public function testNamedNameIsLimitedTo200Characters()
    {
        $this->assertTrue($this->create($this->model(['kind' => 'named', 'name' => str_repeat('a', 200)])));
        $this->assertFalse($this->create($this->model(['kind' => 'named', 'name' => str_repeat('a', 201)], '200 characters')));
    }

    /**
     * @return void
     */
    public function testNameIsRejectedForOtherKinds()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'auto', 'name' => 'x'], 'name')));
    }

    /**
     * @return void
     */
    public function testRequestIdIsOnlyForCheckpoint()
    {
        $this->assertTrue($this->create($this->model(['kind' => 'checkpoint', 'requestId' => 'r-1'])));
        $this->assertFalse($this->create($this->model(['kind' => 'auto', 'requestId' => 'r-1'], 'requestId')));
    }

    /**
     * @return void
     */
    public function testRestoreNeedsAVersionOfTheSameDoc()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'restore'], 'restoredFromId')));
        $this->assertFalse(
            $this->create($this->model(['kind' => 'restore', 'restoredFromId' => 'v-9'], 'same doc'), ['restoredFrom' => null])
        );
        $this->assertTrue($this->create($this->model(['kind' => 'restore', 'restoredFromId' => 'v-9'])));
    }

    /**
     * @return void
     */
    public function testRestoredFromIsRejectedForOtherKinds()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'auto', 'restoredFromId' => 'v-9'], 'restoredFromId')));
    }

    /**
     * @return void
     */
    public function testStateOfAnotherDocIsRejected()
    {
        $this->assertFalse($this->create($this->model(['kind' => 'auto'], 'stateId'), ['state' => null]));
    }

    /**
     * @return void
     */
    public function testStateUsedByAnotherVersionIsRejected()
    {
        $this->assertFalse(
            $this->create($this->model(['kind' => 'auto'], 'another version'), ['versionOfState' => (object) ['id' => 'v-1']])
        );
    }

    /**
     * @return void
     */
    public function testUpdateIsRefused()
    {
        $model = $this->model([], 'cannot be changed');

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @return void
     */
    public function testSchemaVersionMustBeAPositiveInteger()
    {
        foreach ([0, -1, '', 'abc', null, [1]] as $value) {
            $this->assertFalse($this->create($this->model(['kind' => 'auto', 'schemaVersion' => $value], 'schemaVersion')));
        }
        $model = $this->model(['kind' => 'auto', 'schemaVersion' => '2']);
        $this->assertTrue($this->create($model));
        $this->assertSame(2, $model->schemaVersion);
    }

    /**
     * @return void
     */
    public function testRequestIdIsLimitedTo36Characters()
    {
        $this->assertTrue($this->create($this->model(['kind' => 'checkpoint', 'requestId' => str_repeat('a', 36)])));
        $this->assertFalse($this->create($this->model(['kind' => 'checkpoint', 'requestId' => str_repeat('a', 37)], 'requestId')));
    }

    /**
     * @return void
     */
    public function testTextFieldsAreStoredTrimmed()
    {
        $model = $this->model(['kind' => 'named', 'name' => ' Draft ']);
        $this->assertTrue($this->create($model));
        $this->assertSame('Draft', $model->name);
    }

    /**
     * @param  ModelInterface $model
     * @param  array          $found Overrides of what the finders return
     * @return bool
     */
    private function create($model, array $found = [])
    {
        return $this->behavior($found)->notify('beforeValidationOnCreate', $model);
    }

    /**
     * @param  array $found
     * @return docversionBehavior
     */
    private function behavior(array $found)
    {
        $found += [
            'doc' => (object) ['locked' => 0],
            'state' => (object) ['byteSize' => 42],
            'versionOfState' => null,
            'restoredFrom' => (object) ['id' => 'v-9'],
        ];
        $behavior = $this->getMockBuilder(docversionBehavior::class)
            ->onlyMethods(['findDoc', 'findState', 'findVersionOfState', 'findRestoredFrom'])
            ->getMock();
        $behavior->method('findDoc')->willReturn($found['doc']);
        $behavior->method('findState')->willReturn($found['state']);
        $behavior->method('findVersionOfState')->willReturn($found['versionOfState']);
        $behavior->method('findRestoredFrom')->willReturn($found['restoredFrom']);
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
        $model->projectId = 'project-1';
        $model->stateId = 'state-1';
        $model->schemaVersion = 1;
        foreach ($attributes as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }
}
