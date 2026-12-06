<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * What became of one suggestion of a Docassist run (Docs AI): accepted, edited (accepted after the person changed
 * it), rejected, or expired (removed by the collab server with no decision). One row per suggestion, written by the
 * collab server with the token of the person who decided; createdUser is that person. docassistdecisionBehavior
 * takes the doc and project from the Docassist row, refuses a second row for the same (docassistId, suggestionId)
 * so retries are safe, and allows one update: adding a reason to a rejected row that has none, by its creator.
 * A decision may arrive after the run is closed. No auditBehavior and no delete route. Reads are authorized by
 * doc.get and writes by doccontent.update (permission map, D-075).
 */
$models['Docassistdecision'] = array(
    'tableName' => 'docassistdecisions',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_DOCASSISTDECISION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'docassistId' => array(
            'name' => 'docassistId',
            'label' => 'LBL_DOCASSISTDECISION_DOCASSIST',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'docId' => array(
            'name' => 'docId',
            'label' => 'LBL_DOCASSISTDECISION_DOC',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_DOCASSISTDECISION_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'suggestionId' => array(
            'name' => 'suggestionId',
            'label' => 'LBL_DOCASSISTDECISION_SUGGESTION',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'outcome' => array(
            'name' => 'outcome',
            'label' => 'LBL_DOCASSISTDECISION_OUTCOME',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
        ),
        'reason' => array(
            'name' => 'reason',
            'label' => 'LBL_DOCASSISTDECISION_REASON',
            'type' => 'text',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_DOCASSISTDECISION_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_DOCASSISTDECISION_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_DOCASSISTDECISION_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_DOCASSISTDECISION_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'docassistId_suggestionId' => array(
            'type' => 'unique',
            'columns' => array('docassistId', 'suggestionId'),
        ),
        'docIdDateCreated' => ['type' => 'index', 'columns' => ['docId', 'dateCreated']],
        'projectIdDateCreated' => ['type' => 'index', 'columns' => ['projectId', 'dateCreated']],
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'docassist' => array(
                'primaryKey' => 'docassistId',
                'relatedModel' => '\Gaia\MVC\Models\Docassist',
                'relatedKey' => 'id'
            ),
            'doc' => array(
                'primaryKey' => 'docId',
                'relatedModel' => '\Gaia\MVC\Models\Doc',
                'relatedKey' => 'id'
            ),
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\Gaia\MVC\Models\Project',
                'relatedKey' => 'id'
            ),
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\Gaia\MVC\Models\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'docassistdecisionBehavior',
        'dateCreatedBehavior',
        'createdUserBehavior',
    ),
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'permissions' => [
            'get' => 'doc.get',
            'create' => 'doccontent.update',
            'update' => 'doccontent.update',
        ],
    ],
);

return $models;
