<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * A workspace's configured instance of a connector (Integrations D-003). `credentials` holds one ciphertext per
 * secret field and is returned masked; `config` holds the plain fields. integrationconnectionBehavior must stay
 * before auditBehavior's update hook sees changes: it encrypts first, so audits only hold ciphertext.
 */
$models['Integrationconnection'] = array(
    'tableName' => 'integration_connections',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'connectorKey' => array(
            'name' => 'connectorKey',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CONNECTOR_KEY',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'connectorVersion' => array(
            'name' => 'connectorVersion',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CONNECTOR_VERSION',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'name' => array(
            'name' => 'name',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_NAME',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'credentials' => array(
            'name' => 'credentials',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CREDENTIALS',
            'type' => 'text',
            'null' => true,
            'secure' => true,
        ),
        // The SHA-256 hash of the webhook URL's secret (HookSecret, Integrations D-007); never returned.
        'hookSecret' => array(
            'name' => 'hookSecret',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_HOOK_SECRET',
            'type' => 'varchar',
            'length' => '64',
            'null' => true,
            'secure' => true,
        ),
        'config' => array(
            'name' => 'config',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CONFIG',
            'type' => 'text',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'active',
        ),
        'failureStreak' => array(
            'name' => 'failureStreak',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_FAILURE_STREAK',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // Integrations D-009: the connection's circuit breaker, written only by CircuitBreaker (not by a save).
        // closed or open; open with circuitRetryAt passed is half-open, when one probe call may run.
        'circuitState' => array(
            'name' => 'circuitState',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CIRCUIT_STATE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'closed',
        ),
        'circuitOpenedAt' => array(
            'name' => 'circuitOpenedAt',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CIRCUIT_OPENED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'circuitRetryAt' => array(
            'name' => 'circuitRetryAt',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CIRCUIT_RETRY_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'circuitOpenings' => array(
            'name' => 'circuitOpenings',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CIRCUIT_OPENINGS',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // Integrations D-009: why the connection is disabled by the system ('circuit' after circuit.disableAfterFailures
        // failures) and since when; written only by CircuitBreaker, cleared when a successful test re-enables it.
        'disabledReason' => array(
            'name' => 'disabledReason',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_DISABLED_REASON',
            'type' => 'varchar',
            'length' => '20',
            'null' => true,
        ),
        'disabledAt' => array(
            'name' => 'disabledAt',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_DISABLED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'serviceUserId' => array(
            'name' => 'serviceUserId',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_SERVICE_USER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'ownerId' => array(
            'name' => 'ownerId',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_OWNER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        // Limits D-002: this record's overrides of the limits catalog, a JSON object of key => number;
        // null overrides nothing. limitsBehavior validates it and needs workspace.update to change it.
        'limits' => array(
            'name' => 'limits',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_LIMITS',
            'type' => 'text',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_CONNECTIONS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'workspaceId' => 'index',
        'connectorKey' => 'index',
        'status' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'workspace' => array(
                'primaryKey' => 'workspaceId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workspace',
                'relatedKey' => 'id'
            ),
            'owner' => array(
                'primaryKey' => 'ownerId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
            'serviceUser' => array(
                'primaryKey' => 'serviceUserId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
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
    'behaviors' => array(
        'integrationconnectionBehavior',
        'limitsBehavior',
        'runtimeKeyCapsBehavior',
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'softDeleteBehavior',
    ),
);

return $models;
