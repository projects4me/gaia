<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The link between a Gaia record and the remote record a connection created or targets for it (Integrations D-013,
 * PP-012): the connection and its workspace, the Gaia side (entityType, the Gaia model name such as Issue, and
 * localId) and the remote side (remoteType such as jira.issue, remoteId, the human remoteKey such as PROJ-12 and
 * remoteUrl). remoteVersion, lastSyncedHash and lastSyncedAt are for the later sync work and stay null until then.
 * A Gaia record has at most one remote record of a type per connection, and a remote record one Gaia record.
 * Written by Gaia\Libraries\Integrations\Links\LinkStore, never through the API: the resource is read-only, read by
 * workspace admins (IntegrationlinkController). Deleting the connection or the Gaia record leaves the link. Times are
 * UTC.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationlink'] = array(
    'tableName' => 'integration_links',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATIONLINK_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATIONLINK_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_INTEGRATIONLINK_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true,
        ),
        'entityType' => array(
            'name' => 'entityType',
            'label' => 'LBL_INTEGRATIONLINK_ENTITY_TYPE',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
        ),
        'localId' => array(
            'name' => 'localId',
            'label' => 'LBL_INTEGRATIONLINK_LOCAL_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'remoteType' => array(
            'name' => 'remoteType',
            'label' => 'LBL_INTEGRATIONLINK_REMOTE_TYPE',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'remoteId' => array(
            'name' => 'remoteId',
            'label' => 'LBL_INTEGRATIONLINK_REMOTE_ID',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'remoteKey' => array(
            'name' => 'remoteKey',
            'label' => 'LBL_INTEGRATIONLINK_REMOTE_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'remoteUrl' => array(
            'name' => 'remoteUrl',
            'label' => 'LBL_INTEGRATIONLINK_REMOTE_URL',
            'type' => 'text',
            'null' => true,
        ),
        'remoteVersion' => array(
            'name' => 'remoteVersion',
            'label' => 'LBL_INTEGRATIONLINK_REMOTE_VERSION',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'lastSyncedHash' => array(
            'name' => 'lastSyncedHash',
            'label' => 'LBL_INTEGRATIONLINK_LAST_SYNCED_HASH',
            'type' => 'varchar',
            'length' => '64',
            'null' => true,
        ),
        'lastSyncedAt' => array(
            'name' => 'lastSyncedAt',
            'label' => 'LBL_INTEGRATIONLINK_LAST_SYNCED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATIONLINK_DATE_CREATED',
            'type' => 'datetime',
            'null' => false,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATIONLINK_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // One remote record of a type per Gaia record and connection: the key LinkStore::link upserts on.
        'connectionId_entityType_localId_remoteType' => array(
            'type' => 'unique',
            'columns' => array('connectionId', 'entityType', 'localId', 'remoteType'),
        ),
        // One Gaia record per remote record and connection (LinkStore::findByRemote).
        'connectionId_remoteType_remoteId' => array(
            'type' => 'unique',
            'columns' => array('connectionId', 'remoteType', 'remoteId'),
        ),
        'workspaceId' => 'index',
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
                'relatedKey' => 'id',
            ),
            'workspace' => array(
                'primaryKey' => 'workspaceId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workspace',
                'relatedKey' => 'id',
            ),
        ),
    ),
    'behaviors' => array(),
    // Read by workspace admins (workspace.update on top of integrationlink.get), checked by the controller.
    'acl' => [],
);

return $models;
