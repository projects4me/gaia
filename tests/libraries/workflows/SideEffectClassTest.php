<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ActorCatalog;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\SideEffectClass;
use PHPUnit\Framework\TestCase;

/**
 * Guards that every workflow node kind declares a known side-effect class,
 * so a new kind cannot be added without one.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SideEffectClassTest extends TestCase
{
    public function testEveryKindDeclaresAKnownClass()
    {
        $catalog = new NodeKindCatalog();
        $count = 0;
        foreach ($catalog->categories() as $category) {
            foreach ($this->kindsOf($catalog, $category) as $kind) {
                $class = $catalog->sideEffectOf($kind);
                $this->assertTrue(SideEffectClass::isValid($class), "{$category}/{$kind} has no valid side-effect class");
                $count++;
            }
        }
        $this->assertGreaterThan(10, $count);
    }

    public function testEveryRunnableActionAndActorIsACatalogKind()
    {
        $catalog = new NodeKindCatalog();
        foreach ($this->privateConstant(ActionCatalog::class, 'ACTIONS') as $kind => $class) {
            $this->assertTrue($catalog->has(NodeKindCatalog::ACTION, $kind));
            $this->assertTrue(SideEffectClass::isValid($catalog->sideEffectOf($kind)));
        }
        foreach ($this->privateConstant(ActorCatalog::class, 'ACTORS') as $kind => $class) {
            $this->assertTrue($catalog->has(NodeKindCatalog::ACTOR, $kind));
            $this->assertTrue(SideEffectClass::isValid($catalog->sideEffectOf($kind)));
        }
    }

    public function testDeclaredClassesOfTheExistingKinds()
    {
        $catalog = new NodeKindCatalog();
        foreach (['issue.created', 'schedule', 'filter', 'switch', 'end'] as $kind) {
            $this->assertSame(SideEffectClass::PURE, $catalog->sideEffectOf($kind), $kind);
        }
        foreach (['set_field', 'set_status', 'assign', 'add_comment', 'create_issue', 'create_wiki', 'ask_user'] as $kind) {
            $this->assertSame(SideEffectClass::INTERNAL_WRITE, $catalog->sideEffectOf($kind), $kind);
        }
        $this->assertSame(SideEffectClass::AGENT, $catalog->sideEffectOf('run_agent'));
        $this->assertSame(SideEffectClass::INTERNAL_WRITE, $catalog->sideEffectOf('notify'));
        $this->assertSame(SideEffectClass::EXTERNAL_WRITE, $catalog->sideEffectOf('call_tool'));
        $this->assertSame(SideEffectClass::WAIT, $catalog->sideEffectOf('delay'));
        $this->assertSame(SideEffectClass::WAIT, $catalog->sideEffectOf('wait_until'));
    }

    public function testLaneMapping()
    {
        $this->assertSame('internal', SideEffectClass::lane(SideEffectClass::PURE));
        $this->assertSame('internal', SideEffectClass::lane(SideEffectClass::INTERNAL_WRITE));
        $this->assertSame('external', SideEffectClass::lane(SideEffectClass::EXTERNAL_READ));
        $this->assertSame('external', SideEffectClass::lane(SideEffectClass::EXTERNAL_WRITE));
        $this->assertSame('agent', SideEffectClass::lane(SideEffectClass::AGENT));
        $this->assertSame('agent', (new NodeKindCatalog())->laneOf('run_agent'));
        $this->assertSame('internal', (new NodeKindCatalog())->laneOf('issue.created'));
        $this->assertSame('internal', (new NodeKindCatalog())->laneOf('set_field'));
        $this->assertSame('external', (new NodeKindCatalog())->laneOf('call_tool'));
        $this->assertSame('internal', SideEffectClass::lane(SideEffectClass::WAIT));
        $this->assertSame('internal', (new NodeKindCatalog())->laneOf('delay'));
    }

    public function testUnknownClassAndKindAreRefused()
    {
        $this->assertFalse(SideEffectClass::isValid('nope'));
        $this->expectException(\InvalidArgumentException::class);
        SideEffectClass::lane('nope');
    }

    public function testUnknownKindIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        (new NodeKindCatalog())->sideEffectOf('no_such_kind');
    }

    /**
     * @return string[]
     */
    private function kindsOf(NodeKindCatalog $catalog, $category)
    {
        $method = new \ReflectionMethod($catalog, 'kinds');

        return array_keys($method->invoke($catalog)[$category]);
    }

    /**
     * @return array
     */
    private function privateConstant($class, $name)
    {
        return (new \ReflectionClass($class))->getReflectionConstant($name)->getValue();
    }
}
