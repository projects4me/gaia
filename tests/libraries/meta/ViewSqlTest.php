<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Meta;

use Gaia\Libraries\Clock\OverdueViewSettings;
use Gaia\Libraries\Meta\ViewSettings;
use Gaia\Libraries\Meta\ViewSql;
use Gaia\Libraries\Runtime\RuntimeConfig;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ViewSql: a view's SQL is its metadata viewSql, with each {{name}} filled from its viewSettings class
 * as a whole number; a missing or wrong value stops the migration.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ViewSqlTest extends TestCase
{
    /**
     * A view without settings keeps its SQL as written.
     *
     * @return void
     */
    public function testSqlWithoutSettingsIsKept()
    {
        $this->assertSame('SELECT 1 AS x', ViewSql::of(['viewSql' => 'SELECT 1 AS x']));
    }

    /**
     * A placeholder in a view without settings stops the migration rather than reach Postgres.
     *
     * @return void
     */
    public function testPlaceholderWithoutSettingsIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        ViewSql::of(['viewSql' => 'SELECT {{x}}']);
    }

    /**
     * A placeholder that is not a plain {{name}} (here with spaces) stops the migration.
     *
     * @return void
     */
    public function testMalformedPlaceholderIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        ViewSql::of(['viewSql' => 'SELECT {{ a }}', 'viewSettings' => ViewSqlTestSettings::class]);
    }

    /**
     * Each placeholder gets its setting's value.
     *
     * @return void
     */
    public function testPlaceholdersAreFilledFromTheSettings()
    {
        $sql = ViewSql::of([
            'viewSql' => 'SELECT {{a}} AS a, {{b}} AS b, {{a}} AS again',
            'viewSettings' => ViewSqlTestSettings::class,
        ]);

        $this->assertSame('SELECT 5 AS a, 70 AS b, 5 AS again', $sql);
    }

    /**
     * A placeholder without a value stops the migration.
     *
     * @return void
     */
    public function testPlaceholderWithoutValueIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        ViewSql::of(['viewSql' => 'SELECT {{missing}}', 'viewSettings' => ViewSqlTestSettings::class]);
    }

    /**
     * A settings class that is not a ViewSettings is refused.
     *
     * @return void
     */
    public function testUnknownSettingsClassIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        ViewSql::of(['viewSql' => 'SELECT {{a}}', 'viewSettings' => \stdClass::class]);
    }

    /**
     * The overdue view is built with the runtime's configured graces and heartbeat deadline.
     *
     * @return void
     */
    public function testOverdueViewSettingsAreTheRuntimeGraces()
    {
        $config = new RuntimeConfig(['overdue' => ['scheduleGraceSeconds' => 30, 'leaseGraceSeconds' => 45]]);

        $this->assertSame(
            ['scheduleGraceSeconds' => 30, 'leaseGraceSeconds' => 45, 'heartbeatDeadlineSeconds' => 120],
            (new OverdueViewSettings($config))->values()
        );
    }
}

/**
 * Settings for ViewSqlTest.
 */
class ViewSqlTestSettings implements ViewSettings
{
    /**
     * {@inheritdoc}
     */
    public function values(): array
    {
        return ['a' => 5, 'b' => 70];
    }
}
