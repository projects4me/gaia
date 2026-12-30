<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The custom fields of one trigger on an integration connection (Integrations D-029): the request, and the result once
 * the `integration.fields` job has run. Created by `POST` with `connectionId` and `eventType` (the behaviour checks them
 * and the caller's workspace-admin right; FieldListQueueComponent queues the job in the save's transaction), read with
 * `GET`, never changed or deleted by a request. It holds the status (`pending`, `done`, `failed`), the fields (a JSON
 * list of `{path, title, type}`, at most 300, `truncated` when the remote listed more), the error and when it finished,
 * never a credential. Rows older than a day are deleted by the `integrationfieldlist.cleanup` schedule. Rights are the
 * connection's.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationfieldlist'] = array(
    'tableName' => 'integration_field_lists',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'eventType' => array(
            'name' => 'eventType',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_EVENT_TYPE',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_STATUS',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
            'default' => 'pending',
        ),
        'fields' => array(
            'name' => 'fields',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_FIELDS',
            'type' => 'text',
            'null' => true,
        ),
        'truncated' => array(
            'name' => 'truncated',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_TRUNCATED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'finishedAt' => array(
            'name' => 'finishedAt',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_FINISHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_INTEGRATION_FIELD_LISTS_DELETED',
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
        'integrationfieldlistBehavior',
    ),
);

return $models;
