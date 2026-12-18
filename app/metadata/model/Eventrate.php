<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * How many events or webhook deliveries of one name a workspace saw in one hour (Runtime D-016, PP-018): the hourly
 * rollup of the outbox and the webhook inbox that capacity estimation reads, kept longer than the rows it counts.
 * Written only by Gaia\Libraries\Capacity\EventRateRollup. Internal: no controller, no route, no ACL.
 *
 * - source: `event` (an outbox row) or `webhook` (an inbox row).
 * - name: the outbox eventName, or the webhook event type.
 * - connectionId: the webhook's connection; null for events.
 * - hourStart: the start of the hour (UTC) the count is for.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Eventrate'] = array(
    'tableName' => 'event_rates',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_EVENTRATE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_EVENTRATE_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'source' => array(
            'name' => 'source',
            'label' => 'LBL_EVENTRATE_SOURCE',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
        ),
        'name' => array(
            'name' => 'name',
            'label' => 'LBL_EVENTRATE_NAME',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_EVENTRATE_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'hourStart' => array(
            'name' => 'hourStart',
            'label' => 'LBL_EVENTRATE_HOUR_START',
            'type' => 'datetime',
            'null' => false,
        ),
        'count' => array(
            'name' => 'count',
            'label' => 'LBL_EVENTRATE_COUNT',
            'type' => 'int',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // One row per workspace, source, name, connection and hour. Rows with a null workspace or connection never
        // conflict, so the rollup only ever writes hours after the last one it rolled up (EventRateRollup).
        'workspaceId_source_name_connectionId_hourStart' => array(
            'type' => 'unique',
            'columns' => array('workspaceId', 'source', 'name', 'connectionId', 'hourStart'),
        ),
        // The rollup's watermark and the retention cleanup's cutoff.
        'hourStart' => 'index',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
