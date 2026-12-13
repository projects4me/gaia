<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\MisfirePolicy;
use Gaia\Libraries\Clock\ScheduleDefinition;
use Gaia\Libraries\Runtime\RuntimeConfig;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ScheduleDefinition (Clock D-001): the checks on a schedule's definition and the columns it stores.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDefinitionTest extends TestCase
{
    /**
     * A valid definition stores its columns, UTC and the configured misfire policy filling what is not given.
     *
     * @return void
     */
    public function testColumnsFillTheDefaults()
    {
        $definition = new ScheduleDefinition(
            self::valid(['intervalSeconds' => '300']),
            new RuntimeConfig(['schedules' => ['misfirePolicy' => MisfirePolicy::SKIP]])
        );

        $this->assertSame([
            'name' => 'docs.reconcile',
            'ownerId' => null,
            'workspaceId' => null,
            'expression' => null,
            'timezone' => 'UTC',
            'jobKind' => 'docs.reconcile',
            'lane' => 'internal',
            'ownerType' => 'system',
            'intervalSeconds' => 300,
            'payload' => '{}',
            'misfirePolicy' => MisfirePolicy::SKIP,
        ], $definition->columns());
    }

    /**
     * Only a change of expression, interval or timezone changes a stored schedule's timing.
     *
     * @return void
     */
    public function testChangesTimingOf()
    {
        $definition = new ScheduleDefinition(
            self::valid(['expression' => '0 * * * *', 'intervalSeconds' => null]),
            new RuntimeConfig()
        );
        $row = ['expression' => '0 * * * *', 'intervalSeconds' => null, 'timezone' => 'UTC'];

        $this->assertFalse($definition->changesTimingOf($row));
        $this->assertTrue($definition->changesTimingOf(['timezone' => 'Europe/Berlin'] + $row));
        $this->assertTrue($definition->changesTimingOf(['expression' => null, 'intervalSeconds' => '60'] + $row));
    }

    /**
     * @dataProvider invalid
     * @param array  $definition
     * @param string $message
     * @return void
     */
    public function testRefusesAnInvalidDefinition(array $definition, string $message)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ScheduleDefinition($definition, new RuntimeConfig());
    }

    /**
     * @return array[]
     */
    public static function invalid(): array
    {
        return [
            'no name' => [self::valid(['name' => '']), 'needs a name'],
            'unknown owner type' => [self::valid(['ownerType' => 'user']), 'ownerType'],
            'neither timing' => [self::valid(['intervalSeconds' => null]), 'exactly one'],
            'both timings' => [self::valid(['expression' => '* * * * *']), 'exactly one'],
            'bad timezone' => [self::valid(['intervalSeconds' => null, 'expression' => '* * * * *', 'timezone' => 'Mars/Base']), 'timezone'],
            'closed lane' => [self::valid(['lane' => 'interactive']), 'not open'],
            'fire job kind' => [self::valid(['jobKind' => 'schedule.fire']), 'cannot be schedule.fire'],
            'slot in payload' => [self::valid(['payload' => ['slot' => 'x']]), 'slot key'],
            'list payload' => [self::valid(['payload' => [1, 2]]), 'object'],
            'unknown policy' => [self::valid(['misfirePolicy' => 'later']), 'misfire policy'],
            'long name' => [self::valid(['name' => str_repeat('n', 101)]), 'at most 100'],
        ];
    }

    /**
     * @param array $changes
     * @return array
     */
    private static function valid(array $changes = []): array
    {
        return $changes + [
            'name' => 'docs.reconcile',
            'ownerType' => 'system',
            'intervalSeconds' => 60,
            'jobKind' => 'docs.reconcile',
            'lane' => 'internal',
        ];
    }
}
