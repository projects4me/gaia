<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * A worker's database connections, within its connection budget (Runtime D-004). A worker is its own process, so it
 * never shares the web tier's connections. It uses two: the control connection (LISTEN, claim, lease renewal, failure
 * and release, each short and committed at once) and the work connection, which the handler's transaction runs on.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerConnections
{
    /**
     * @var int
     */
    private $limit;

    /**
     * @var callable
     */
    private $openControl;

    /**
     * @var callable
     */
    private $openWork;

    /**
     * @var AdapterInterface|null
     */
    private $control;

    /**
     * @var AdapterInterface|null
     */
    private $work;

    /**
     * @var int
     */
    private $opened = 0;

    /**
     * @param int $limit How many connections the worker may open (RuntimeConfig::workerConnections)
     * @param callable $openControl fn(): AdapterInterface, a new connection of its own
     * @param callable $openWork fn(): AdapterInterface, the connection Gaia's models use (the shared `db` service)
     */
    public function __construct(int $limit, callable $openControl, callable $openWork)
    {
        $this->limit = $limit;
        $this->openControl = $openControl;
        $this->openWork = $openWork;
    }

    /**
     * @return AdapterInterface
     * @throws \OverflowException When the budget has no room left
     */
    public function control(): AdapterInterface
    {
        if ($this->control === null) {
            $this->control = $this->open($this->openControl);
            if ($this->control === $this->work) {
                throw new \LogicException('The control connection must not be the work connection.');
            }
        }

        return $this->control;
    }

    /**
     * @return AdapterInterface
     * @throws \OverflowException When the budget has no room left
     */
    public function work(): AdapterInterface
    {
        if ($this->work === null) {
            $this->work = $this->open($this->openWork);
            if ($this->work === $this->control) {
                // Lease renewal, failure and LISTEN must stay outside the handler's transaction.
                throw new \LogicException('The work connection must not be the control connection.');
            }
        }

        return $this->work;
    }

    /**
     * @return int How many connections were opened
     */
    public function opened(): int
    {
        return $this->opened;
    }

    /**
     * Close the connections opened.
     *
     * @return void
     */
    public function close(): void
    {
        foreach ([$this->control, $this->work] as $db) {
            if ($db !== null) {
                $db->close();
            }
        }
        $this->control = null;
        $this->work = null;
    }

    /**
     * @param callable $open
     * @return AdapterInterface
     */
    private function open(callable $open): AdapterInterface
    {
        if ($this->opened >= $this->limit) {
            throw new \OverflowException("The worker may open at most {$this->limit} database connections.");
        }
        $db = $open();
        $this->opened++;

        return $db;
    }
}
