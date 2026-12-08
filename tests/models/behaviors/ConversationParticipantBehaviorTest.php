<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Conversations\ParticipantRules;
use Gaia\MVC\Models\Behaviors\conversationParticipantBehavior;
use Gaia\Tests\Libraries\Conversations\FakeThreadRecords;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../libraries/conversations/FakeThreadRecords.php';
require_once __DIR__ . '/ThreadFakeModel.php';

/**
 * Unit tests for conversationParticipantBehavior over in-memory records. The
 * rules are covered by ParticipantRulesTest, the API by the api-tester thread
 * cases.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConversationParticipantBehaviorTest extends TestCase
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

    public function testParticipantCreateLocksTheRoomAndTakesItsProject()
    {
        $model = ThreadFakeModel::make(['conversationRoomId' => 'g1', 'userId' => 'u2', 'projectId' => 'other']);

        $this->assertTrue($this->participant('beforeValidationOnCreate', $model));
        $this->assertSame('p1', $model->projectId);
        $this->assertSame([ParticipantRules::lockName('g1')], $this->locks);
    }

    public function testParticipantCreateRefusalCancelsTheSave()
    {
        $model = ThreadFakeModel::make(['conversationRoomId' => 'g1', 'userId' => 'u9']);

        $this->assertFalse($this->participant('beforeValidationOnCreate', $model));
        $this->assertSame([ParticipantRules::NOT_MEMBER], $model->texts);
    }

    public function testParticipantUpdateKeepsTheStoredProject()
    {
        $stored = ['conversationRoomId' => 'g1', 'userId' => 'u2', 'projectId' => 'p1'];
        $model = ThreadFakeModel::make(array_merge($stored, ['projectId' => 'other']), $stored);

        $this->assertTrue($this->participant('beforeValidationOnUpdate', $model));
        $this->assertSame('p1', $model->projectId);
    }

    public function testDirectParticipantDeleteIsRefused()
    {
        $model = ThreadFakeModel::make(['conversationRoomId' => 'd1', 'userId' => 'u2']);
        $this->assertFalse($this->participant('beforeDelete', $model));
        $this->assertSame([ParticipantRules::DIRECT_FIXED], $model->texts);

        $model = ThreadFakeModel::make(['conversationRoomId' => 'g1', 'userId' => 'u2']);
        $this->assertTrue($this->participant('beforeDelete', $model));
    }

    /**
     * @param  string           $event
     * @param  ThreadFakeModel  $model
     * @return mixed
     */
    private function participant($event, $model)
    {
        $behavior = new conversationParticipantBehavior([], new ParticipantRules($this->records), $this->lockSpy());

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
