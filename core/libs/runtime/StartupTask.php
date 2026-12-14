<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Work a long-running worker does once when it starts, after the schedule sync, such as bringing stored data in line
 * with a new rule (e.g. WorkflowVersionBackfill). It must be idempotent and safe to run by workers starting together;
 * the worker logs a failure and goes on, so the next worker start tries again.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface StartupTask
{
    /**
     * A short name for the log.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Do the work.
     *
     * @return mixed
     * @throws \Throwable When it fails
     */
    public function run();
}
