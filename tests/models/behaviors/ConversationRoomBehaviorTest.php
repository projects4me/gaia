<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Conversations\ThreadRoomRules;
use Gaia\MVC\Models\Behaviors\conversationRoomBehavior;
use Gaia\Tests\Libraries\Conversations\FakeThreadRecords;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../libraries/conversations/FakeThreadRecords.php';
require_once __DIR__ . '/ThreadFakeModel.php';

/**
 * Unit tests for conversationRoomBehavior over in-memory records. The rules
 * are covered by ThreadRoomRulesTest, the API by the api-tester thread cases.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConversationRoomBehaviorTest extends TestCase
{
    /**
     * @var string[] Lock names taken, in order
     */
    private $locks = [];

    /**
     * @var FakeThreadRecords
     */
    private $records;

    protected function setUp(): void
    {
        $this->records = FakeThreadRecords::withMembers(['p1' => ['u1', 'u2']]);
        $this->records->rooms['g1'] = [
            'id' => 'g1', 'roomType' => 'group', 'projectId' => 'p1', 'createdUser' => 'u1', 'directUserId' => '',
        ];
        $this->records->rooms['d1'] = [
            'id' => 'd1', 'roomType' => 'direct', 'projectId' => 'p1', 'createdUser' => 'u1', 'directUserId' => 'u2',
        ];
    }

    public function testDirectRoomCreateLocksThePairAndSetsItsKey()
    {
        $model = ThreadFakeModel::make([
            'roomType' => 'direct', 'subject' => null, 'projectId' => 'p1', 'createdUser' => 'u1',
            'directUserId' => 'u2', 'directKey' => 'sent',
        ]);

        $this->assertTrue($this->room('beforeValidationOnCreate', $model));
        $this->assertSame('u1:u2', $model->directKey);
        $this->assertSame('', $model->subject);
        $this->assertSame([ThreadRoomRules::lockName('p1', 'u1:u2')], $this->locks);
    }

    public function testOtherRoomCreateClearsDirectFieldsWithoutALock()
    {
        $model = ThreadFakeModel::make([
            'roomType' => 'group', 'subject' => 'S', 'projectId' => 'p1', 'createdUser' => 'u1',
            'directUserId' => null, 'directKey' => 'sent',
        ]);

        $this->assertTrue($this->room('beforeValidationOnCreate', $model));
        $this->assertNull($model->directKey);
        $this->assertSame([], $this->locks);
    }

    public function testRoomCreateRefusalCancelsTheSave()
    {
        $model = ThreadFakeModel::make([
            'roomType' => 'direct', 'subject' => 'Hi', 'projectId' => 'p1', 'createdUser' => 'u1', 'directUserId' => 'u2',
        ]);

        $this->assertFalse($this->room('beforeValidationOnCreate', $model));
        $this->assertSame([ThreadRoomRules::SUBJECT_ON_DIRECT], $model->texts);
        $this->assertSame(['subject'], $model->messages);
    }

    public function testRoomUpdateKeepsTheStoredKeyAndRefusesATypeChange()
    {
        $stored = ['roomType' => 'direct', 'subject' => '', 'directUserId' => 'u2', 'directKey' => 'u1:u2'];

        $model = ThreadFakeModel::make(array_merge($stored, ['directKey' => 'x']), $stored);
        $this->assertTrue($this->room('beforeValidationOnUpdate', $model));
        $this->assertSame('u1:u2', $model->directKey);

        $model = ThreadFakeModel::make(array_merge($stored, ['roomType' => 'group']), $stored);
        $this->assertFalse($this->room('beforeValidationOnUpdate', $model));
        $this->assertSame([ThreadRoomRules::IMMUTABLE], $model->texts);
    }

    /**
     * @param  string           $event
     * @param  ThreadFakeModel  $model
     * @return mixed
     */
    private function room($event, $model)
    {
        $behavior = new conversationRoomBehavior([], new ThreadRoomRules($this->records), $this->lockSpy());

        return $behavior->notify($event, $model);
    }

    /**
     * @return callable
     */
    private function lockSpy()
    {
        $locks = &$this->locks;

        return function ($model, $name) use (&$locks) {
            $locks[] = $name;
        };
    }
}
