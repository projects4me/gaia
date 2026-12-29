<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The choices of one operation input field on an integration connection (Integrations D-026): the request, and the
 * result once the `integration.options` job has run. Created by `POST` with `connectionId`, `operation`, `field` and
 * `context` (the behaviour checks them and the caller's workspace-admin right; OptionListQueueComponent queues the job in
 * the save's transaction), read with `GET`, never changed or deleted by a request. It holds the status (`pending`,
 * `done`, `failed`), the options (a JSON list of `{value, label}`, at most 500, `truncated` when the remote listed more),
 * the error and when it finished, never a credential. Rows older than a day are deleted by the `integrationoptionlist.cleanup`
 * schedule. Rights are the connection's.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationoptionlist'] = array(
    'tableName' => 'integration_option_lists',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'operation' => array(
            'name' => 'operation',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_OPERATION',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'field' => array(
            'name' => 'field',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_FIELD',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'context' => array(
            'name' => 'context',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_CONTEXT',
            'type' => 'text',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_STATUS',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
            'default' => 'pending',
        ),
        'options' => array(
            'name' => 'options',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_OPTIONS',
            'type' => 'text',
            'null' => true,
        ),
        'truncated' => array(
            'name' => 'truncated',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_TRUNCATED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'finishedAt' => array(
            'name' => 'finishedAt',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_FINISHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_OPTION_LISTS_DELETED',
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
        'integrationoptionlistBehavior',
    ),
);

return $models;
