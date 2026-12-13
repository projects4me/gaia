<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Runs the jobs of one kind (Runtime D-004). A handler is a class `<Name>Handler` in `core/libs/runtime/handlers/`
 * (namespace `Gaia\Libraries\Runtime\Handlers`) with a constructor that takes no arguments; JobHandlers finds it there,
 * so a new kind adds a file and edits no registry.
 *
 * The worker calls handle inside a transaction on the shared `db` connection, which Gaia's models use: the handler's
 * writes and the job's completion commit together. Returning means the job succeeded. Throwing rolls the writes back
 * and the job is retried or made dead by what was thrown (a JobError's class; any other Throwable is retryable,
 * Runtime D-003). A job may run more than once (at-least-once), so a handler must be safe to repeat.
 *
 * A handler must not commit or roll back the job's transaction, and must not use SIGALRM: the worker uses it to
 * interrupt a job past its time budget or the shutdown grace period. Catching that interrupt does not save the job.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface JobHandler
{
    /**
     * @return string The job kind this handler runs, e.g. `integration.poll`
     */
    public function kind(): string;

    /**
     * @param Job $job
     * @param JobContext $context Lets a long handler keep its lease
     * @return void
     * @throws \Throwable When the job failed
     */
    public function handle(Job $job, JobContext $context): void;
}
