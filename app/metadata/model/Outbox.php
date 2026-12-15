<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The transactional outbox of the durable runtime (PP-001): one row per event
 * a write raised, appended by OutboxWriter in the writer's own transaction and
 * turned into runs later by the dispatcher. Internal: no controller, no route,
 * no ACL; nothing outside the runtime reads or writes it.
 */
$models['Outbox'] = array(
    'tableName' => 'outbox',
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_OUTBOX_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        // The event's identity; the dispatcher keys its runs on it.
        'eventId' => array(
            'name' => 'eventId',
            'label' => 'LBL_OUTBOX_EVENT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        // A name from app/metadata/events.php.
        'eventName' => array(
            'name' => 'eventName',
            'label' => 'LBL_OUTBOX_EVENT_NAME',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_OUTBOX_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_OUTBOX_PROJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // The model of the record the event is about, e.g. `Issue`.
        'resourceType' => array(
            'name' => 'resourceType',
            'label' => 'LBL_OUTBOX_RESOURCE_TYPE',
            'type' => 'varchar',
            'length' => '50',
            'null' => true,
        ),
        'resourceId' => array(
            'name' => 'resourceId',
            'label' => 'LBL_OUTBOX_RESOURCE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // JSON: the event snapshot TriggerPayload builds.
        'payload' => array(
            'name' => 'payload',
            'label' => 'LBL_OUTBOX_PAYLOAD',
            'type' => 'text',
            'null' => false,
        ),
        // JSON: {type: person|run|connection, id, chain: [runIds], depth}.
        'origin' => array(
            'name' => 'origin',
            'label' => 'LBL_OUTBOX_ORIGIN',
            'type' => 'text',
            'null' => false,
        ),
        // W3C traceparent of the request that wrote the row, when traced.
        'traceparent' => array(
            'name' => 'traceparent',
            'label' => 'LBL_OUTBOX_TRACEPARENT',
            'type' => 'varchar',
            'length' => '55',
            'null' => true,
        ),
        'createdAt' => array(
            'name' => 'createdAt',
            'label' => 'LBL_OUTBOX_CREATED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        // Null until the dispatcher has turned the row into runs.
        'dispatchedAt' => array(
            'name' => 'dispatchedAt',
            'label' => 'LBL_OUTBOX_DISPATCHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'eventId' => 'unique',
        // The dispatcher's queue: only the rows not yet dispatched, oldest first.
        'undispatched' => array(
            'type' => 'index',
            'columns' => array('createdAt', 'id'),
            'where' => '"dispatchedAt" IS NULL',
        ),
        // The retention cleanup's question: which rows were dispatched before its cutoff.
        'dispatched_dispatchedAt' => array(
            'type' => 'index',
            'columns' => array('dispatchedAt'),
            'where' => '"dispatchedAt" IS NOT NULL',
        ),
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
