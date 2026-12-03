<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Schedules;

/**
 * Runs the handler the registry names for a recorded tick (Schedules D-001).
 * A handler that throws never escapes: the failure is logged (name, slot,
 * error class) and the result is `failed`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Schedules
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDispatcher
{
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    /**
     * Seconds a handler may run when the configuration gives none.
     */
    public const DEFAULT_DEADLINE_SECONDS = 20;

    /**
     * @var ScheduleRegistry
     */
    private $registry;

    /**
     * @var int
     */
    private $deadlineSeconds;

    /**
     * @var object|null logger with an error() method
     */
    private $logger;

    /**
     * @param ScheduleRegistry $registry
     * @param int              $deadlineSeconds seconds a handler may run
     * @param object|null      $logger          logger with an error() method
     */
    public function __construct(ScheduleRegistry $registry, int $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS, $logger = null)
    {
        $this->registry = $registry;
        $this->deadlineSeconds = $deadlineSeconds > 0 ? $deadlineSeconds : self::DEFAULT_DEADLINE_SECONDS;
        $this->logger = $logger;
    }

    /**
     * Runs the schedule's handler for the slot. A schedule without a handler
     * has no work and is done.
     *
     * @param  string             $name
     * @param  \DateTimeImmutable $slot
     * @return string STATUS_DONE or STATUS_FAILED
     */
    public function dispatch(string $name, \DateTimeImmutable $slot): string
    {
        try {
            $handler = $this->resolve($name);
            if ($handler === null) {
                return self::STATUS_DONE;
            }
            $deadline = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('+' . $this->deadlineSeconds . ' seconds');
            $handler->run($slot, $deadline);

            return self::STATUS_DONE;
        } catch (\Throwable $e) {
            $this->log($name, $slot, $e);

            return self::STATUS_FAILED;
        }
    }

    /**
     * @param  string $name
     * @return ScheduleHandler|null
     * @throws \UnexpectedValueException when the named class is not a handler
     */
    private function resolve(string $name): ?ScheduleHandler
    {
        $class = $this->registry->handler($name);
        if ($class === null) {
            return null;
        }
        if (!class_exists($class) || !is_subclass_of($class, ScheduleHandler::class)) {
            throw new \UnexpectedValueException("Schedule '{$name}' names '{$class}', which is not a ScheduleHandler");
        }

        return new $class();
    }

    /**
     * @param string             $name
     * @param \DateTimeImmutable $slot
     * @param \Throwable         $e
     */
    private function log(string $name, \DateTimeImmutable $slot, \Throwable $e): void
    {
        global $logger;
        $target = $this->logger ?? $logger;
        if ($target) {
            $target->error(sprintf(
                'Schedule handler failed | name=%s slot=%s error=%s',
                $name,
                $slot->format('c'),
                get_class($e)
            ));
        }
    }
}
