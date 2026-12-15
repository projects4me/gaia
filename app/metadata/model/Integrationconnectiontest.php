<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One test of an integration connection (PP-008, Integrations D-005): the request to run the connector's side-effect-free
 * `test`, and its result once the `integration.test` job has run. Created by `POST` with `connectionId` (the behaviour
 * checks it and the caller's workspace-admin right; ConnectionTestQueueComponent queues the job in the save's
 * transaction), read with `GET`, never changed or deleted by a request. It holds only the status (`queued`, `passed`,
 * `failed`), the message, the missing scopes and when it finished, never a credential. Rights are the connection's.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationconnectiontest'] = array(
    'tableName' => 'integration_connection_tests',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_STATUS',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
            'default' => 'queued',
        ),
        'message' => array(
            'name' => 'message',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_MESSAGE',
            'type' => 'text',
            'null' => true,
        ),
        'missingScopes' => array(
            'name' => 'missingScopes',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_MISSING_SCOPES',
            'type' => 'text',
            'null' => true,
        ),
        'finishedAt' => array(
            'name' => 'finishedAt',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_FINISHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_CONNECTION_TESTS_DELETED',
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
        'dateCreated' => 'index',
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
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'softDeleteBehavior',
        'integrationconnectiontestBehavior',
    ),
);

return $models;
