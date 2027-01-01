<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Issues\IssueLookupRules;
use Gaia\MVC\Models\Behaviors\issueLookupBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for issueLookupBehavior over fake rules: which fields it checks on create and update, the defaults it
 * writes and the messages it appends. The rules are covered by IssueLookupRulesTest, the API by the api-tester cases.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueLookupBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testCreateFillsDefaultsThenChecksEveryLookupField()
    {
        $rules = $this->rules();
        $model = LookupFakeModel::make(['projectId' => 'p1', 'priority' => null, 'statusId' => null, 'typeId' => 't1']);

        $this->assertTrue($this->notify('beforeValidationOnCreate', $model, $rules));
        $this->assertSame('medium', $model->priority);
        $this->assertSame('s1', $model->statusId);
        $this->assertSame('Open', $model->status);
        $this->assertSame(
            ['p1', [
                'priority' => 'medium', 'statusId' => 's1', 'typeId' => 't1', 'milestoneId' => null, 'status' => 'Open',
            ]],
            $rules->checked
        );
    }

    /**
     * @return void
     */
    public function testARefusedFieldAppendsItsMessageAndCancels()
    {
        $model = LookupFakeModel::make(['projectId' => 'p1', 'priority' => 'Urgent', 'statusId' => 's1', 'typeId' => 't1']);

        $this->assertFalse($this->notify('beforeValidationOnCreate', $model, $this->rules()));
        $this->assertSame(['priority'], $model->messages);
        $this->assertSame(['bad priority'], $model->texts);
        $this->assertSame('Urgent', $model->priority);
    }

    /**
     * @return void
     */
    public function testUpdateChecksOnlyTheChangedFieldsAndStoresTheNormalisedValue()
    {
        $rules = $this->rules();
        $old = ['projectId' => 'p1', 'priority' => 'Medium', 'statusId' => 's0', 'typeId' => 't1', 'milestoneId' => null];
        $model = LookupFakeModel::make(['statusId' => 's1'] + $old, $old);

        $this->assertTrue($this->notify('beforeValidationOnUpdate', $model, $rules));
        $this->assertSame(['p1', ['statusId' => 's1']], $rules->checked);
        $this->assertSame('Open', $model->status);
        $this->assertSame('Medium', $model->priority);
    }

    /**
     * @return void
     */
    public function testAnUpdateChangingNoLookupFieldIsNotChecked()
    {
        $rules = $this->rules();
        $old = ['projectId' => 'p1', 'priority' => 'Medium', 'statusId' => null, 'typeId' => 't1', 'milestoneId' => null];
        $model = LookupFakeModel::make($old, $old);

        $this->assertTrue($this->notify('beforeValidationOnUpdate', $model, $rules));
        $this->assertNull($rules->checked);
    }

    /**
     * @return void
     */
    public function testCreatePassesTheStatusNameToTheDefaults()
    {
        $rules = $this->rules();
        $model = LookupFakeModel::make(['projectId' => 'p1', 'priority' => 'low', 'status' => 'Review', 'typeId' => 't1']);

        $this->notify('beforeValidationOnCreate', $model, $rules);

        $this->assertSame('Review', $rules->given['status']);
    }

    /**
     * @return void
     */
    public function testANonScalarValueOnUpdateIsCheckedNotCompared()
    {
        $rules = $this->rules();
        $old = ['projectId' => 'p1', 'priority' => 'medium', 'statusId' => 's1', 'typeId' => 't1', 'milestoneId' => null];
        $model = LookupFakeModel::make(['statusId' => ['x']] + $old, $old);

        $this->notify('beforeValidationOnUpdate', $model, $rules);

        $this->assertSame(['p1', ['statusId' => ['x']]], $rules->checked);
    }

    /**
     * @param  string           $event
     * @param  LookupFakeModel  $model
     * @param  IssueLookupRules $rules
     * @return mixed
     */
    private function notify($event, $model, $rules)
    {
        return (new issueLookupBehavior([], $rules))->notify($event, $model);
    }

    /**
     * Rules that default to medium and s1, refuse "Urgent" and name status s1 "Open".
     *
     * @return IssueLookupRules
     */
    private function rules()
    {
        return new class extends IssueLookupRules {
            public $checked;

            public $given;

            public function defaults(string $projectId, array $values): array
            {
                $this->given = $values;
                $defaults = [];
                if (empty($values['priority'])) {
                    $defaults['priority'] = 'medium';
                }
                if (empty($values['statusId'])) {
                    $defaults += ['statusId' => 's1', 'status' => 'Open'];
                }
                return $defaults;
            }

            public function check(string $projectId, array $values): array
            {
                $this->checked = [$projectId, $values];
                if (($values['priority'] ?? '') === 'Urgent') {
                    return ['values' => [], 'errors' => ['priority' => 'bad priority']];
                }
                return ['values' => isset($values['statusId']) ? ['status' => 'Open'] : [], 'errors' => []];
            }
        };
    }
}

/**
 * The fake issue, keeping the message fields and texts.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LookupFakeModel extends \Phalcon\Mvc\Model
{
    public $projectId;

    public $priority;

    public $statusId;

    public $status;

    public $typeId;

    public $milestoneId;

    /**
     * @var string[]
     */
    public $messages = [];

    /**
     * @var string[]
     */
    public $texts = [];

    /**
     * @var array
     */
    private $fakeSnapshot = [];

    /**
     * A model without the ORM's constructor (no DI or metadata needed).
     *
     * @param  array $attributes
     * @param  array $snapshot
     * @return self
     */
    public static function make(array $attributes, array $snapshot = [])
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach ($attributes as $name => $value) {
            $model->$name = $value;
        }
        $model->fakeSnapshot = $snapshot;
        return $model;
    }

    /**
     * @param  string $attribute
     * @return mixed
     */
    public function readAttribute(string $attribute)
    {
        return $this->$attribute;
    }

    /**
     * @param  string $attribute
     * @param  mixed  $value
     * @return void
     */
    public function writeAttribute(string $attribute, $value): void
    {
        $this->$attribute = $value;
    }

    /**
     * @param  \Phalcon\Messages\MessageInterface $message
     * @return \Phalcon\Mvc\ModelInterface
     */
    public function appendMessage(\Phalcon\Messages\MessageInterface $message): \Phalcon\Mvc\ModelInterface
    {
        $this->messages[] = $message->getField();
        $this->texts[] = $message->getMessage();
        return $this;
    }

    /**
     * @return array
     */
    public function getSnapshotData(): array
    {
        return $this->fakeSnapshot;
    }
}
