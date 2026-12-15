<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * A person's opt-out of proactive AI on a doc (Docs AI). While the row exists Clio does not act proactively on that
 * person's edits; Ask and Review still work. Opting back in deletes the row; soft-deleted rows stay so the AI metrics
 * can count opt-outs over time. docaioptoutBehavior takes the project from the doc, makes the user always the current
 * user, refuses a second active row per (docId, userId) and lets only that user delete it. No update route.
 * Reads, creates and deletes are authorized by doc.get (permission map, D-075): any reader of the doc may opt
 * themselves out. The ares service client may read (D-066).
 */
$models['Docaioptout'] = array(
    'tableName' => 'docaioptouts',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_DOCAIOPTOUT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'docId' => array(
            'name' => 'docId',
            'label' => 'LBL_DOCAIOPTOUT_DOC',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_DOCAIOPTOUT_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'userId' => array(
            'name' => 'userId',
            'label' => 'LBL_DOCAIOPTOUT_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_DOCAIOPTOUT_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_DOCAIOPTOUT_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_DOCAIOPTOUT_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_DOCAIOPTOUT_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'docIdUserId' => ['type' => 'index', 'columns' => ['docId', 'userId']],
        'projectId' => 'INDEX',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'doc' => array(
                'primaryKey' => 'docId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doc',
                'relatedKey' => 'id'
            ),
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id'
            ),
            'user' => array(
                'primaryKey' => 'userId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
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
        'docaioptoutBehavior',
        'dateCreatedBehavior',
        'createdUserBehavior',
        'softDeleteBehavior',
    ),
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'permissions' => [
            'get' => 'doc.get',
            'create' => 'doc.get',
            'delete' => 'doc.get',
        ],
        'service' => [
            'actions' => ['get'],
            'kinds' => ['ares'],
            // As Doc's ares rule: only projects whose AI is on (rbac D-088).
            'filter' => "Docaioptout.deleted = false AND Docaioptout.projectId IN (SELECT DocaioptoutProjectai.projectId FROM Gaia\\MVC\\Models\\Projectai DocaioptoutProjectai WHERE DocaioptoutProjectai.enabled = true AND DocaioptoutProjectai.deleted = false)",
            'ignoreGroups' => true,
        ],
    ],
);

return $models;
