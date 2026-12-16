<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitSettingMeta;
use Gaia\Libraries\Limits\SystemLimitValues;
use PHPUnit\Framework\TestCase;

/**
 * `meta.limit` on the Settings resources of limits (Limits D-001), in single and list documents.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitSettingMetaTest extends TestCase
{
    protected function setUp(): void
    {
        SystemLimitValues::forget();
    }

    protected function tearDown(): void
    {
        SystemLimitValues::forget();
    }

    private function meta(array $settings = []): LimitSettingMeta
    {
        return new LimitSettingMeta(new LimitResolver(LimitCatalog::documented(), new FakeSystemLimitValues($settings)));
    }

    public function testASingleLimitSettingCarriesItsLimit(): void
    {
        $document = ['data' => ['type' => 'setting', 'id' => 'a', 'attributes' => ['name' => 'retry.maxAttempts', 'settingValue' => '12']]];

        $decorated = $this->meta()->decorateDocument($document);

        $this->assertSame([
            'unit' => 'count',
            'default' => 8,
            'minimum' => 1,
            'maximum' => 20,
            'overridableBy' => ['system', 'connector', 'workflow'],
            'effective' => 12,
        ], $decorated['data']['meta']['limit']);
    }

    public function testAnEmptyValueIsEffectivelyTheDefault(): void
    {
        $document = ['data' => ['type' => 'setting', 'id' => 'a', 'attributes' => ['name' => 'retry.maxAttempts', 'settingValue' => null]]];

        $this->assertSame(8, $this->meta()->decorateDocument($document)['data']['meta']['limit']['effective']);
    }

    public function testWithoutTheValueTheSavedSettingIsUsed(): void
    {
        $document = ['data' => [['type' => 'Setting', 'id' => 'a', 'attributes' => ['name' => 'retry.maxAttempts']]]];

        $this->assertSame(5, $this->meta(['retry.maxAttempts' => '5'])->decorateDocument($document)['data'][0]['meta']['limit']['effective']);
    }

    public function testOtherSettingsAndResourcesAreLeftAlone(): void
    {
        $document = ['data' => [
            ['type' => 'Setting', 'id' => 'a', 'attributes' => ['name' => 'email.smtpHost', 'settingValue' => 'x']],
            ['type' => 'Setting', 'id' => 'b', 'attributes' => ['settingValue' => '3']],
            ['type' => 'issue', 'id' => 'c', 'attributes' => ['name' => 'retry.maxAttempts']],
        ]];

        $this->assertSame($document, $this->meta()->decorateDocument($document));
    }
}
