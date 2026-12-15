<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One worker process of the durable runtime (Runtime D-010): who runs (host, pid, lanes), since when, and when it last
 * reported in. The worker writes its own row (WorkerRegistry) and never checks anything itself; the overdue view reads
 * `lastSeenAt` against the heartbeat deadline. Internal: no controller, no route, no ACL; nothing outside the runtime
 * reads or writes it. Times are UTC; the retention cleanup deletes the rows whose lastSeenAt is older than its period
 * (Runtime D-008, config/retention.php).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Worker'] = array(
    'tableName' => 'workers',
    'fts' => false,
    'fields' => array(
        // One per process: generated when the worker starts.
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_WORKER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'host' => array(
            'name' => 'host',
            'label' => 'LBL_WORKER_HOST',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'pid' => array(
            'name' => 'pid',
            'label' => 'LBL_WORKER_PID',
            'type' => 'int',
            'null' => false,
        ),
        // Comma-separated lane names the worker runs.
        'lanes' => array(
            'name' => 'lanes',
            'label' => 'LBL_WORKER_LANES',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'startedAt' => array(
            'name' => 'startedAt',
            'label' => 'LBL_WORKER_STARTED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'lastSeenAt' => array(
            'name' => 'lastSeenAt',
            'label' => 'LBL_WORKER_LAST_SEEN_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        // Null while the worker runs; set by a graceful shutdown.
        'stoppedAt' => array(
            'name' => 'stoppedAt',
            'label' => 'LBL_WORKER_STOPPED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // The overdue view's question: which workers are still running, and when did they last report.
        'running' => array(
            'type' => 'index',
            'columns' => array('lastSeenAt'),
            'where' => '"stoppedAt" IS NULL',
        ),
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
