<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobError;

/**
 * The error ports of a step that can fail (Workflows D-008; Process Platform — Workflow and BPM engine §4.2 Error
 * handling, §4.3): an action (other than end) or an actor may have an edge from `error`, which catches every
 * failure, and from `error:<class>`, which catches a failure of one class. A specific port wins over the catch-all.
 *
 * The classes are the runtime's (Runtime D-003), less rate limited, which counts as retryable, plus `timeout`:
 * - `retryable`: a failure that may pass on its own and still failed on the job's last attempt (any Throwable that is
 *   not a JobError or a WorkflowStepException, as for the runtime);
 * - `non_retryable`: a failure that will not pass by trying again (every WorkflowStepException: a setting or record
 *   the step cannot work with);
 * - `needs_attention`: a failure someone has to fix (credentials, permissions);
 * - `timeout`: a StepTimeoutError, retried like a retryable failure.
 *
 * Error ports are optional: publishing never asks for them to be connected.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ErrorPorts
{
    /**
     * The port that catches every failure.
     */
    public const CATCH_ALL = 'error';

    /**
     * What a class-specific port's name starts with.
     */
    public const PREFIX = 'error:';

    public const RETRYABLE = JobError::RETRYABLE;
    public const NON_RETRYABLE = JobError::NON_RETRYABLE;
    public const NEEDS_ATTENTION = JobError::NEEDS_ATTENTION;
    public const TIMEOUT = 'timeout';

    /**
     * The error classes, in the order their ports are offered.
     */
    public const CLASSES = [self::RETRYABLE, self::NON_RETRYABLE, self::NEEDS_ATTENTION, self::TIMEOUT];

    /**
     * Whether a node of this kind can fail and so may have error ports: an action other than end, an actor, or a
     * sub-process or loop over items (a call that cannot start).
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function canFail($category, $kind)
    {
        return $category === NodeKindCatalog::ACTOR
            || ($category === NodeKindCatalog::ACTION && $kind !== NodeKindCatalog::END)
            || NodeKindCatalog::callsWorkflow($category, $kind);
    }

    /**
     * Every error port: the catch-all, then one per class.
     *
     * @return string[]
     */
    public static function all()
    {
        $ports = [self::CATCH_ALL];
        foreach (self::CLASSES as $class) {
            $ports[] = self::PREFIX . $class;
        }

        return $ports;
    }

    /**
     * The ports a failure of this class may take, the one that wins first: its own port, then the catch-all.
     *
     * @param  string $class
     * @return string[]
     */
    public static function forClass($class)
    {
        return [self::PREFIX . $class, self::CATCH_ALL];
    }

    /**
     * The class of a step's failure.
     *
     * @param  \Throwable $error
     * @return string One of CLASSES
     */
    public static function classOf(\Throwable $error)
    {
        if ($error instanceof StepTimeoutError) {
            return self::TIMEOUT;
        }
        if ($error instanceof WorkflowStepException) {
            return self::NON_RETRYABLE;
        }
        if ($error instanceof JobError) {
            $class = $error->errorClass();

            return in_array($class, self::CLASSES, true) ? $class : self::RETRYABLE;
        }

        return self::RETRYABLE;
    }

    /**
     * Whether the runtime tries a step that failed with this class again while the job has attempts left.
     *
     * @param  string $class
     * @return bool
     */
    public static function retried($class)
    {
        return $class === self::RETRYABLE || $class === self::TIMEOUT;
    }
}
