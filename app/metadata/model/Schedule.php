<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * A schedule as data (Clock D-001; PP-004): a definition (a cron `expression` read in `timezone`, or `intervalSeconds`)
 * and the work it queues on each occurrence (`jobKind` on `lane` with `payload`, a JSON object). Its next occurrence
 * is always one live `schedule.fire` job, due at `nextDueAt`; firing it queues the work and the following fire job in
 * one transaction. Status: active, paused, disabled; `nextDueAt` is null unless active. `misfirePolicy` says what a
 * fire after an outage runs (fire_once, fire_all, skip; Clock D-002). The owner (`ownerType` system, workflownode or
 * integration, and `ownerId`) is who keeps the definition up to date. Internal: no controller, no route, no ACL;
 * written only through Gaia\Libraries\Clock\Schedules and ScheduleFiring. Times are UTC.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Schedule'] = array(
    'tableName' => 'schedules',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_SCHEDULE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        // Unique; the owner's handle on the schedule, and the prefix of its work jobs' idempotency keys.
        'name' => array(
            'name' => 'name',
            'label' => 'LBL_SCHEDULE_NAME',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'ownerType' => array(
            'name' => 'ownerType',
            'label' => 'LBL_SCHEDULE_OWNER_TYPE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'ownerId' => array(
            'name' => 'ownerId',
            'label' => 'LBL_SCHEDULE_OWNER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_SCHEDULE_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // Exactly one of expression and intervalSeconds is set.
        'expression' => array(
            'name' => 'expression',
            'label' => 'LBL_SCHEDULE_EXPRESSION',
            'type' => 'varchar',
            'length' => '100',
            'null' => true,
        ),
        'intervalSeconds' => array(
            'name' => 'intervalSeconds',
            'label' => 'LBL_SCHEDULE_INTERVAL_SECONDS',
            'type' => 'int',
            'null' => true,
        ),
        // IANA name the expression is read in.
        'timezone' => array(
            'name' => 'timezone',
            'label' => 'LBL_SCHEDULE_TIMEZONE',
            'type' => 'varchar',
            'length' => '64',
            'null' => false,
            'default' => 'UTC',
        ),
        'jobKind' => array(
            'name' => 'jobKind',
            'label' => 'LBL_SCHEDULE_JOB_KIND',
            'type' => 'varchar',
            'length' => '60',
            'null' => false,
        ),
        'lane' => array(
            'name' => 'lane',
            'label' => 'LBL_SCHEDULE_LANE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        // A JSON object; each work job gets it plus `slot`.
        'payload' => array(
            'name' => 'payload',
            'label' => 'LBL_SCHEDULE_PAYLOAD',
            'type' => 'text',
            'null' => false,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_SCHEDULE_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'active',
        ),
        'nextDueAt' => array(
            'name' => 'nextDueAt',
            'label' => 'LBL_SCHEDULE_NEXT_DUE_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'misfirePolicy' => array(
            'name' => 'misfirePolicy',
            'label' => 'LBL_SCHEDULE_MISFIRE_POLICY',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'fire_once',
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_SCHEDULE_DATE_CREATED',
            'type' => 'datetime',
            'null' => false,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_SCHEDULE_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'name' => array(
            'type' => 'unique',
            'columns' => array('name'),
        ),
        // The overdue view's question: which active schedules are due.
        'active_nextDueAt' => array(
            'type' => 'index',
            'columns' => array('nextDueAt'),
            'where' => 'status = \'active\'',
        ),
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
