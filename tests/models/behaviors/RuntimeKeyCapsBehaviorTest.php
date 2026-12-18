<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Execution\RuntimeKeyCaps;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\MVC\Models\Behaviors\runtimeKeyCapsBehavior;
use Gaia\MVC\Models\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for runtimeKeyCapsBehavior (Integrations D-006): a saved workspace or connection has its key cap
 * rewritten after the save; other events do nothing.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeKeyCapsBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    /**
     * @return array [behavior, recorder] where the recorder lists the syncs made
     */
    private function behavior(): array
    {
        $log = new \ArrayObject();
        $caps = new class ($this->createMock(JobQueue::class), $log) extends RuntimeKeyCaps {
            private $log;

            public function __construct($queue, $log)
            {
                parent::__construct($queue);
                $this->log = $log;
            }

            public function syncConnection(\Phalcon\Mvc\ModelInterface $connection): void
            {
                $this->log[] = 'connection';
            }

            public function syncWorkspace(\Phalcon\Mvc\ModelInterface $workspace): void
            {
                $this->log[] = 'workspace';
            }
        };
        $holds = new class ($log) extends ConnectionKeyHolds {
            private $log;

            public function __construct($log)
            {
                $this->log = $log;
            }

            public function sync(array $ids): int
            {
                $this->log[] = 'holds ' . implode(',', $ids);
                return count($ids);
            }
        };
        $behavior = new class ($caps, $holds) extends runtimeKeyCapsBehavior {
            private $caps;
            private $holds;

            public function __construct($caps, $holds)
            {
                $this->caps = $caps;
                $this->holds = $holds;
            }

            protected function caps()
            {
                return $this->caps;
            }

            protected function holds()
            {
                return $this->holds;
            }
        };

        return [$behavior, $log];
    }

    public function testASavedConnectionSyncsItsCapAndItsHold(): void
    {
        [$behavior, $log] = $this->behavior();

        $behavior->notify('afterSave', $this->model(['id' => 'c-1']));

        $this->assertSame(['connection', 'holds c-1'], $log->getArrayCopy());
    }

    public function testASavedWorkspaceSyncsItsCap(): void
    {
        [$behavior, $log] = $this->behavior();

        $behavior->notify('afterSave', new Workspace());

        $this->assertSame(['workspace'], $log->getArrayCopy());
    }

    public function testOtherEventsDoNothing(): void
    {
        [$behavior, $log] = $this->behavior();

        $behavior->notify('beforeSave', $this->model(['id' => 'c-1']));

        $this->assertSame([], $log->getArrayCopy());
    }
}
