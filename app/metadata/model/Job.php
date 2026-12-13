<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One unit of background work in the durable runtime's Postgres queue (PP-002; Runtime D-001). Written and claimed
 * only through Gaia\Libraries\Runtime\JobQueue (raw SQL with bound parameters, inside the caller's transaction), so it
 * has no behaviours. The API reads it and moves its status (replay, cancel) for system administrators (Runtime D-008):
 * it is in no project, so only the job.* permissions, granted by hand, open it.
 *
 * Status: queued, leased, succeeded, failed (will retry), dead (no attempts left), cancelled. `cancelRequestedAt` flags
 * a leased job whose run was cancelled; its handler stops at its next safe point. Times are UTC.
 * Indexes: `claim` serves the claim query (lane, priority, dueAt among queued jobs); `live_idempotencyKey` makes
 * the idempotency key unique among live (queued or leased) jobs; `leased_concurrencyKey` counts the leased jobs of a
 * concurrency key at claim time.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Job'] = array(
    'tableName' => 'jobs',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_JOB_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'lane' => array(
            'name' => 'lane',
            'label' => 'LBL_JOB_LANE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'kind' => array(
            'name' => 'kind',
            'label' => 'LBL_JOB_KIND',
            'type' => 'varchar',
            'length' => '60',
            'null' => false,
        ),
        'priority' => array(
            'name' => 'priority',
            'label' => 'LBL_JOB_PRIORITY',
            'type' => 'int',
            'null' => false,
            'default' => 100,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_JOB_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'queued',
        ),
        'dueAt' => array(
            'name' => 'dueAt',
            'label' => 'LBL_JOB_DUE_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'attempts' => array(
            'name' => 'attempts',
            'label' => 'LBL_JOB_ATTEMPTS',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        'maxAttempts' => array(
            'name' => 'maxAttempts',
            'label' => 'LBL_JOB_MAX_ATTEMPTS',
            'type' => 'int',
            'null' => false,
            'default' => 8,
        ),
        'idempotencyKey' => array(
            'name' => 'idempotencyKey',
            'label' => 'LBL_JOB_IDEMPOTENCY_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'concurrencyKey' => array(
            'name' => 'concurrencyKey',
            'label' => 'LBL_JOB_CONCURRENCY_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'leaseOwner' => array(
            'name' => 'leaseOwner',
            'label' => 'LBL_JOB_LEASE_OWNER',
            'type' => 'varchar',
            'length' => '100',
            'null' => true,
        ),
        'leaseExpiresAt' => array(
            'name' => 'leaseExpiresAt',
            'label' => 'LBL_JOB_LEASE_EXPIRES_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'runId' => array(
            'name' => 'runId',
            'label' => 'LBL_JOB_RUN_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'stepId' => array(
            'name' => 'stepId',
            'label' => 'LBL_JOB_STEP_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'payload' => array(
            'name' => 'payload',
            'label' => 'LBL_JOB_PAYLOAD',
            'type' => 'text',
            'null' => true,
        ),
        'lastError' => array(
            'name' => 'lastError',
            'label' => 'LBL_JOB_LAST_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'traceparent' => array(
            'name' => 'traceparent',
            'label' => 'LBL_JOB_TRACEPARENT',
            'type' => 'varchar',
            'length' => '55',
            'null' => true,
        ),
        'createdAt' => array(
            'name' => 'createdAt',
            'label' => 'LBL_JOB_CREATED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'finishedAt' => array(
            'name' => 'finishedAt',
            'label' => 'LBL_JOB_FINISHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'cancelRequestedAt' => array(
            'name' => 'cancelRequestedAt',
            'label' => 'LBL_JOB_CANCEL_REQUESTED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'claim' => array(
            'type' => 'index',
            'columns' => array('lane', 'priority', 'dueAt'),
            'where' => 'status = \'queued\'',
        ),
        'live_idempotencyKey' => array(
            'type' => 'unique',
            'columns' => array('idempotencyKey'),
            'where' => 'status IN (\'queued\', \'leased\')',
        ),
        'leased_concurrencyKey' => array(
            'type' => 'index',
            'columns' => array('concurrencyKey'),
            'where' => 'status = \'leased\'',
        ),
        'runId' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasMany' => array(
            'attempts' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Jobattempt',
                'relatedKey' => 'jobId',
            ),
        ),
    ),
    'behaviors' => array(),
    // System work: no project scope, open to the roles granted job.get / job.update (D-008).
    'acl' => [],
);

return $models;
