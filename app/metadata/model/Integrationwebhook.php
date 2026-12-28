<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * A webhook Gaia registers on a connection's remote system (Integrations D-016), for remotes whose webhooks can only
 * be created through their API (Trello, Asana). A workspace admin creates the row with `connectionId`, `scope` (the
 * remote object watched) and `callbackUrl` (the connection's hook URL, Integrations D-007); integrationwebhookBehavior
 * checks them and fills the rest. `remoteWebhookId`, `status`, `error` and `handshakeSecret` are the system's: the
 * registering job writes them. `handshakeSecret` is encrypted with SettingsCipher and never returned; the controller
 * also masks the secret in `callbackUrl`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationwebhook'] = array(
    'tableName' => 'integration_webhooks',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'scope' => array(
            'name' => 'scope',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_SCOPE',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'callbackUrl' => array(
            'name' => 'callbackUrl',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_CALLBACK_URL',
            'type' => 'text',
            'null' => false,
        ),
        'remoteWebhookId' => array(
            'name' => 'remoteWebhookId',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_REMOTE_WEBHOOK_ID',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'pending',
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        // The secret the remote signs its deliveries with, encrypted with SettingsCipher; never returned.
        'handshakeSecret' => array(
            'name' => 'handshakeSecret',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_HANDSHAKE_SECRET',
            'type' => 'text',
            'null' => true,
            'secure' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_WEBHOOKS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'connectionId' => 'index',
        'workspaceId' => 'index',
        'status' => 'index',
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
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
            'modifiedBy' => array(
                'primaryKey' => 'modifiedUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    // integrationwebhookBehavior runs before auditBehavior, so audits only hold the encrypted handshake secret.
    'behaviors' => array(
        'integrationwebhookBehavior',
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'softDeleteBehavior',
    ),
);

return $models;
