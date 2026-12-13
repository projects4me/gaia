<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Clock\ClockSubscribers;
use Gaia\MVC\Models\Behaviors\clocktickBehavior;
use PHPUnit\Framework\TestCase;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for clocktickBehavior (Schedules D-002): a known subscriber, a
 * whole sequence from 0, a whole interval from 1 and an ISO 8601 `at` stored
 * in UTC.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClocktickBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testAValidTickIsNormalisedForTheUpsert()
    {
        $model = $this->model(['at' => '2026-12-14T23:00:00.250+05:00', 'sequence' => '81234']);

        $this->assertTrue($this->create($model));
        $this->assertSame('2026-12-14 18:00:00', $model->at);
        $this->assertSame(81234, $model->sequence);
        $this->assertSame(1, $model->intervalSeconds);
    }

    /**
     * @return void
     */
    public function testSequenceZeroIsAccepted()
    {
        $this->assertTrue($this->create($this->model(['sequence' => 0])));
    }

    /**
     * @return void
     */
    public function testAnUnknownSubscriberIsRejected()
    {
        $this->assertFalse($this->create($this->model(['subscriber' => 'ares'], 'subscriber')));
        $this->assertFalse($this->create($this->model(['subscriber' => null], 'subscriber')));
    }

    /**
     * @return void
     */
    public function testASequenceThatIsNotAWholeNumberFromZeroIsRejected()
    {
        foreach ([-1, 1.5, '12a', '', null, true, 2147483648] as $sequence) {
            $this->assertFalse($this->create($this->model(['sequence' => $sequence], 'sequence')), var_export($sequence, true));
        }
    }

    /**
     * @return void
     */
    public function testAnIntervalBelowOneSecondIsRejected()
    {
        $this->assertFalse($this->create($this->model(['intervalSeconds' => 0], 'intervalSeconds')));
        $this->assertFalse($this->create($this->model(['intervalSeconds' => null], 'intervalSeconds')));
    }

    /**
     * @return void
     */
    public function testAnAtThatIsNotAnIsoDateTimeIsRejected()
    {
        $this->assertFalse($this->create($this->model(['at' => 'now'], 'at')));
        $this->assertFalse($this->create($this->model(['at' => '2026-02-30T10:00:00Z'], 'at')));
        $this->assertFalse($this->create($this->model(['at' => null], 'at')));
    }

    /**
     * A field left out of the request is never set on the model; reading it must not raise
     * "Access to undefined property" (the CI diagnostics gate fails on that notice, PR #477).
     *
     * @return void
     */
    public function testAFieldMissingFromTheRequestIsRejectedWithoutANotice()
    {
        foreach (['subscriber', 'sequence', 'intervalSeconds', 'at'] as $field) {
            $model = $this->model([], $field);
            unset($model->$field);

            $notices = [];
            set_error_handler(function ($errno, $errstr) use (&$notices) {
                $notices[] = $errstr;
                return true;
            });
            try {
                $this->assertFalse($this->create($model), $field);
            } finally {
                restore_error_handler();
            }
            $this->assertSame([], $notices, $field);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function create($model)
    {
        return (new clocktickBehavior([], new ClockSubscribers(['gaia'])))->notify('beforeValidationOnCreate', $model);
    }

    /**
     * A valid tick, with the given attributes changed.
     *
     * @param  array       $attributes
     * @param  string|null $expect     the field of the one expected message; null for none
     * @return ModelInterface
     */
    private function model(array $attributes, $expect = null)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['readAttribute'])
            ->getMockForAbstractClass();
        $model->method('readAttribute')->willReturnCallback(function ($field) use ($model) {
            return isset($model->{$field}) ? $model->{$field} : null;
        });
        if ($expect !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($expect) {
                    return $message->getField() === $expect;
                })
            );
        } else {
            $model->expects($this->never())->method('appendMessage');
        }
        $tick = $attributes + ['subscriber' => 'gaia', 'sequence' => 1, 'at' => '2026-12-14T18:00:00.000Z', 'intervalSeconds' => 1];
        foreach ($tick as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }
}
