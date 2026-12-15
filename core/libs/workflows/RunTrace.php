<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\MVC\Models\Workflowrun;

/**
 * The trace a run belongs to (Observability PP-007): the traceparent its trigger carried, stored on the run when it
 * started. Every job of the run (step, resume, timer, agent) carries it, so the whole run is one trace; the run's
 * trace wins over the trace of the job or request that enqueues the next job.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunTrace
{
    /**
     * A traceparent that fits the run's column: a valid 55-character value, else null (a bad value never fails a run).
     *
     * @param  mixed $traceparent
     * @return string|null
     */
    public static function normalize($traceparent)
    {
        if (!is_string($traceparent)) {
            return null;
        }
        $traceparent = trim($traceparent);

        return strlen($traceparent) === 55 && TraceContext::isValid($traceparent) ? $traceparent : null;
    }

    /**
     * The traceparent the job of a run carries: the run's own, else the one given (a run that started before it was stored).
     *
     * @param  string|null $runId
     * @param  string|null $fallback
     * @return string|null
     */
    public static function of($runId, $fallback = null)
    {
        if ($runId !== null && $runId !== '') {
            $run = Workflowrun::findFirst([
                'columns' => 'traceparent',
                'conditions' => 'id = :id:',
                'bind' => ['id' => (string) $runId],
            ]);
            if ($run && is_string($run->traceparent) && $run->traceparent !== '') {
                return $run->traceparent;
            }
        }

        return $fallback === null || $fallback === '' ? null : (string) $fallback;
    }
}
