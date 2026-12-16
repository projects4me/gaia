<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitSettingValidator;
use Gaia\Libraries\Limits\SystemLimitValues;
use Gaia\MVC\Models\Behaviors\settingBehavior;
use Gaia\Tests\Libraries\Limits\FakeSystemLimitValues;
use PHPUnit\Framework\TestCase;

/**
 * settingBehavior and the group `limits` (Limits D-001): a value out of range is refused on create and update, other
 * groups are not checked, and a saved limit drops this process's cache of the system values.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SettingBehaviorLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        SystemLimitValues::forget();
    }

    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    public function testAValueAboveTheMaximumIsRefusedOnCreate(): void
    {
        $model = $this->limit('31');

        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['external.totalTimeoutSeconds must be at most 30.'], $model->messages);
    }

    public function testAValueThatIsNotANumberIsRefusedOnUpdate(): void
    {
        $model = SettingFakeModel::make(
            ['name' => 'external.totalTimeoutSeconds', 'groupName' => 'limits', 'settingValue' => '2.5', 'secure' => 0],
            ['name' => 'external.totalTimeoutSeconds', 'groupName' => 'limits', 'settingValue' => '', 'secure' => 0]
        );

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['external.totalTimeoutSeconds must be a whole number of seconds.'], $model->messages);
    }

    public function testAValueInRangeAndAnEmptyValueAreSaved(): void
    {
        foreach (['25', ''] as $value) {
            $model = $this->limit($value);
            $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model), $value);
            $this->assertSame([], $model->messages, $value);
        }
    }

    public function testOtherGroupsAreNotChecked(): void
    {
        $model = SettingFakeModel::make(['name' => 'smtpPort', 'groupName' => 'email', 'settingValue' => 'not a number', 'secure' => 0]);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame([], $model->messages);
    }

    public function testSavingALimitDropsTheCachedSystemValues(): void
    {
        $values = new FakeSystemLimitValues(['external.totalTimeoutSeconds' => '20']);
        $values->values();

        $this->behavior()->notify('afterSave', $this->limit('25'));
        $values->values();

        $this->assertSame(2, $values->reads);
    }

    public function testSavingAnotherGroupKeepsTheCache(): void
    {
        $values = new FakeSystemLimitValues(['external.totalTimeoutSeconds' => '20']);
        $values->values();

        $this->behavior()->notify('afterSave', SettingFakeModel::make(['name' => 'smtpPort', 'groupName' => 'email', 'settingValue' => '25', 'secure' => 0]));
        $values->values();

        $this->assertSame(1, $values->reads);
    }

    private function behavior(): settingBehavior
    {
        return new settingBehavior(null, new LimitSettingValidator(LimitCatalog::documented()));
    }

    private function limit(string $value): SettingFakeModel
    {
        return SettingFakeModel::make(['name' => 'external.totalTimeoutSeconds', 'groupName' => 'limits', 'settingValue' => $value, 'secure' => 0]);
    }
}
