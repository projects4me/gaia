<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The latest clock heartbeat of each subscriber, posted by Hermes (Schedules D-002, Process Platform PP-004). Hermes
 * posts `{subscriber, sequence, at, intervalSeconds}` about once a second; Gaia keeps one row per subscriber, which
 * each tick updates in place (Clocktick::save() upserts on the unique subscriber), and wakes the workers with
 * NOTIFY p4m_clock. `lastTickAt` is the database clock when the tick was recorded; `at` is Hermes' own time, for drift
 * metrics only. Service only: Hermes creates (Rbac D-076), `users` false closes it to user and agent tokens
 * (Rbac D-077). Rows are not deleted.
 */
$models['Clocktick'] = array(
    'tableName' => 'clock_state',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_CLOCKTICK_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'subscriber' => array(
            'name' => 'subscriber',
            'label' => 'LBL_CLOCKTICK_SUBSCRIBER',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
        ),
        'sequence' => array(
            'name' => 'sequence',
            'label' => 'LBL_CLOCKTICK_SEQUENCE',
            'type' => 'int',
            'null' => false,
        ),
        'at' => array(
            'name' => 'at',
            'label' => 'LBL_CLOCKTICK_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'intervalSeconds' => array(
            'name' => 'intervalSeconds',
            'label' => 'LBL_CLOCKTICK_INTERVAL_SECONDS',
            'type' => 'int',
            'null' => false,
        ),
        'lastTickAt' => array(
            'name' => 'lastTickAt',
            'label' => 'LBL_CLOCKTICK_LAST_TICK_AT',
            'type' => 'datetime',
            'null' => false,
            'system' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_CLOCKTICK_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'subscriber' => array(
            'type' => 'unique',
            'columns' => array('subscriber'),
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(
        'clocktickBehavior',
    ),
    'acl' => [
        'users' => false,
        'service' => [
            'actions' => ['create'],
            'kinds' => ['hermes'],
            'fields' => ['subscriber', 'sequence', 'at', 'intervalSeconds'],
        ],
    ],
);

return $models;
