<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\MVC\Models\Behaviors\runtimehealthBehavior;
use PHPUnit\Framework\TestCase;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for runtimehealthBehavior (Runtime D-020): only a service client reports, flags are booleans, the load a
 * number from 0, the cpu count a whole number from 1, memory a percentage and the running suites a list of names.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimehealthBehaviorTest extends TestCase
{
    public function testAValidReportIsNormalisedForTheUpsert(): void
    {
        $model = $this->model(['load1' => '1.5', 'cpuCount' => '8', 'runningSuites' => ['gaia', 'gaia', 'ares'], 'dockerHealthy' => 'true']);

        $this->assertTrue($this->create($model));
        $this->assertSame(1.5, $model->load1);
        $this->assertSame(8, $model->cpuCount);
        $this->assertTrue($model->dockerHealthy);
        $this->assertSame('["gaia","ares"]', $model->runningSuites);
    }

    public function testNoRunningSuitesIsAnEmptyList(): void
    {
        foreach ([[], null, '', '[]'] as $suites) {
            $model = $this->model(['runningSuites' => $suites]);
            $this->assertTrue($this->create($model));
            $this->assertSame('[]', $model->runningSuites);
        }
    }

    public function testACreateWithoutAServiceClientIsRefused(): void
    {
        $this->assertFalse($this->create($this->model(['serviceClientId' => null], 'serviceClientId')));
    }

    public function testAFlagThatIsNotABooleanIsRejected(): void
    {
        $this->assertFalse($this->create($this->model(['dockerHealthy' => 'maybe'], 'dockerHealthy')));
        $this->assertFalse($this->create($this->model(['gaiaReachable' => null], 'gaiaReachable')));
    }

    public function testALoadThatIsNotANumberFromZeroIsRejected(): void
    {
        foreach ([-0.1, 'high', null, NAN, INF] as $load) {
            $this->assertFalse($this->create($this->model(['load1' => $load], 'load1')), var_export($load, true));
        }
    }

    public function testACpuCountThatIsNotAWholeNumberFromOneIsRejected(): void
    {
        foreach ([0, 1.5, 'x', null] as $count) {
            $this->assertFalse($this->create($this->model(['cpuCount' => $count], 'cpuCount')), var_export($count, true));
        }
    }

    public function testMemoryOutsideAPercentageIsRejected(): void
    {
        foreach ([-1, 100.5, 'lots'] as $mem) {
            $this->assertFalse($this->create($this->model(['memAvailablePercent' => $mem], 'memAvailablePercent')), var_export($mem, true));
        }
    }

    public function testRunningSuitesThatAreNotAListOfNamesAreRejected(): void
    {
        foreach ([['a' => 'gaia'], [1], ['bad name'], 'gaia', '{"a":"b"}', array_fill(0, 51, 'x')] as $suites) {
            $this->assertFalse($this->create($this->model(['runningSuites' => $suites], 'runningSuites')), var_export($suites, true));
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    private function create($model)
    {
        return (new runtimehealthBehavior())->notify('beforeValidationOnCreate', $model);
    }

    /**
     * A valid report, with the given attributes changed.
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
        $report = $attributes + [
            'serviceClientId' => 'service-runtime',
            'dockerHealthy' => true,
            'load1' => 0.5,
            'cpuCount' => 4,
            'memAvailablePercent' => 55.5,
            'runningSuites' => [],
            'gaiaReachable' => true,
        ];
        foreach ($report as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }
}
