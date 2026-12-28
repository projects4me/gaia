<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One verified webhook delivery of a declared event type (Integrations D-007, PP-009): the webhook endpoint
 * (IntegrationhookController, WebhookIntake) inserts it and acknowledges at once; the inbound_webhook trigger
 * (a later issue) starts integration flows from it. A delivery id is stored once per connection, so a redelivery is
 * ignored. It keeps the remote record the event names, if any (Integrations D-015). Read-only over the API: there
 * is no create, update or delete route, and reading is for a workspace admin
 * (`workspace.update`, the rule of Workflows D-005), mapped by the permission map (RBAC D-075).
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationinbox'] = array(
    'tableName' => 'integration_inbox',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_INBOX_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATION_INBOX_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_INTEGRATION_INBOX_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'deliveryId' => array(
            'name' => 'deliveryId',
            'label' => 'LBL_INTEGRATION_INBOX_DELIVERY_ID',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'eventType' => array(
            'name' => 'eventType',
            'label' => 'LBL_INTEGRATION_INBOX_EVENT_TYPE',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'payload' => array(
            'name' => 'payload',
            'label' => 'LBL_INTEGRATION_INBOX_PAYLOAD',
            'type' => 'text',
            'null' => true,
        ),
        // The remote record the event is about, when the connector names one (Integrations D-015); null on older
        // rows and for connectors that name none. The inbound_webhook trigger resolves it to the linked Gaia record.
        'remoteType' => array(
            'name' => 'remoteType',
            'label' => 'LBL_INTEGRATION_INBOX_REMOTE_TYPE',
            'type' => 'varchar',
            'length' => '100',
            'null' => true,
        ),
        'remoteId' => array(
            'name' => 'remoteId',
            'label' => 'LBL_INTEGRATION_INBOX_REMOTE_ID',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        // received until the dispatcher takes the row, then processed (it started integration flows) or ignored (none
        // listens to it) (Workflows D-016).
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_INBOX_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'received',
        ),
        'receivedAt' => array(
            'name' => 'receivedAt',
            'label' => 'LBL_INTEGRATION_INBOX_RECEIVED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_INBOX_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_INBOX_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_INBOX_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // A redelivery of the same delivery id is ignored (WebhookInbox::record).
        'connectionId_deliveryId' => array(
            'type' => 'unique',
            'columns' => array('connectionId', 'deliveryId'),
        ),
        'workspaceId' => 'index',
        'status' => 'index',
        // The retention cleanup deletes handled rows by age (Runtime D-011).
        'status_receivedAt' => array('type' => 'index', 'columns' => array('status', 'receivedAt')),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'connection' => array(
                'primaryKey' => 'connectionId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Integrationconnection',
                'relatedKey' => 'id'
            ),
            'workspace' => array(
                'primaryKey' => 'workspaceId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workspace',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(),
    'acl' => [
        'permissions' => [
            'get' => 'workspace.update',
        ],
    ],
);

return $models;
