<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobHandlers;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for JobHandlers: handlers are found by convention in a folder.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobHandlersTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures';

    /**
     * Every *Handler.php file's class is a handler for its kind; other files are ignored and an unknown kind has none.
     *
     * @return void
     */
    public function testFindsTheHandlersOfAFolderByConvention()
    {
        $handlers = JobHandlers::fromDirectory(
            self::FIXTURES . '/handlers',
            'Gaia\\Tests\\Libraries\\Runtime\\Fixtures\\Handlers'
        );

        $this->assertSame(['test.quiet', 'test.record'], $handlers->kinds());
        $this->assertSame('test.record', $handlers->forKind('test.record')->kind());
        $this->assertNull($handlers->forKind('test.unknown'));
    }

    /**
     * A folder that does not exist has no handlers, and Gaia's own folder loads.
     *
     * @return void
     */
    public function testAMissingFolderHasNoHandlersAndGaiasFolderLoads()
    {
        $this->assertSame([], JobHandlers::fromDirectory(self::FIXTURES . '/none', 'X')->kinds());
        $this->assertIsArray(JobHandlers::discover()->kinds());
    }

    /**
     * Two handlers of one kind are refused, naming both.
     *
     * @return void
     */
    public function testRefusesTwoHandlersOfOneKind()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/test\.quiet.*FirstQuietHandler.*SecondQuietHandler/');

        JobHandlers::fromDirectory(
            self::FIXTURES . '/handlers-duplicate',
            'Gaia\\Tests\\Libraries\\Runtime\\Fixtures\\Duplicate'
        );
    }

    /**
     * A handler file must hold the class it is named after.
     *
     * @return void
     */
    public function testRefusesAFileWithoutItsHandlerClass()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/MisnamedHandler/');

        JobHandlers::fromDirectory(self::FIXTURES . '/handlers-wrong', 'Gaia\\Tests\\Libraries\\Runtime\\Fixtures\\Wrong');
    }
}
