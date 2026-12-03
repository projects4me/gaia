<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The schedule registry: every named schedule Hermes ticks for Gaia, keyed by
 * name (Schedules D-001). ScheduleRegistry reads it once per request. A tick
 * (`POST /api/v1/scheduletick`) for a name that is not here is refused.
 *
 * Each entry:
 * - description: what the schedule is for.
 * - interval:    seconds between ticks, a positive whole number. A tick's slot
 *                is its scheduled time cut to this interval (whole multiples
 *                of it since the Unix epoch, in UTC).
 * - handler:     optional class implementing Gaia\Libraries\Schedules\ScheduleHandler,
 *                run once for each new tick; without one a tick has no work.
 * - consumers:   who acts on the tick, for documentation only.
 *
 * Hermes keeps its own allowlist of the schedules it ticks: every name there
 * must be here, with the same interval.
 */

return [
    'docs.reconcile' => [
        'description' => 'Thin out the automatic versions of docs (Docs D-006).',
        'interval' => 3600,
        'handler' => \Gaia\Libraries\Docs\DocsReconcileHandler::class,
        'consumers' => ['docs'],
    ],
];
