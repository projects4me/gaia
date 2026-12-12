<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Doclink'] = array(
    'tableName' => 'doclinks',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_DOCLINKS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_DOCLINKS_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'sourceDocId' => array(
            'name' => 'sourceDocId',
            'label' => 'LBL_DOCLINKS_SOURCE_DOC_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'targetDocId' => array(
            'name' => 'targetDocId',
            'label' => 'LBL_DOCLINKS_TARGET_DOC_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'type' => array(
            'name' => 'type',
            'label' => 'LBL_DOCLINKS_TYPE',
            'type' => 'varchar',
            'length' => '25',
            'null' => false,
        ),
        'targetProjectId' => array(
            'name' => 'targetProjectId',
            'label' => 'LBL_DOCLINKS_TARGET_PROJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_DOCLINKS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_DOCLINKS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_DOCLINKS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_DOCLINKS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_DOCLINKS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_DOCLINKS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_DOCLINKS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'projectId' => 'INDEX',
        'targetProjectId' => 'INDEX',
        'sourceDocId' => 'INDEX',
        'targetDocId' => 'INDEX',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id'
            ),
            'targetProject' => array(
                'primaryKey' => 'targetProjectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id'
            ),
            'sourceDoc' => array(
                'primaryKey' => 'sourceDocId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doc',
                'relatedKey' => 'id'
            ),
            'targetDoc' => array(
                'primaryKey' => 'targetDocId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doc',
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
        'hasMany' => array(
        ),
    ),
    'behaviors' => array(
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'softDeleteBehavior',
        'docLinkBehavior'
    ),
    // A link is part of its source doc (Docs D-018): doc.update on the source
    // doc writes it, doc.get reads it. A row is visible only when both docs'
    // projects are in the reader's scope; the project ids are set from the
    // docs by docLinkBehavior, and a write must name docs the writer can see.
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => [
                'field' => 'projectId',
                'alsoFields' => ['targetProjectId'],
            ],
        ],
        'permissions' => [
            'get' => 'doc.get',
            'create' => 'doc.update',
            'update' => 'doc.update',
            'delete' => 'doc.update',
        ],
        'references' => [
            'sourceDocId' => [
                'relatedModel' => 'Doc',
                'relatedKey' => 'id',
                'projectField' => 'projectId',
            ],
            'targetDocId' => [
                'relatedModel' => 'Doc',
                'relatedKey' => 'id',
                'projectField' => 'projectId',
            ],
        ],
    ],
);

return $models;
