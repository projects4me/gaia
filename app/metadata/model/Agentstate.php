<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Agentstate'] = array(
    'tableName' => 'agentstates',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_AGENTSTATES_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'agentId' => array(
            'name' => 'agentId',
            'label' => 'LBL_AGENTSTATES_AGENT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_AGENTSTATES_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'subjectType' => array(
            'name' => 'subjectType',
            'label' => 'LBL_AGENTSTATES_SUBJECT_TYPE',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
        ),
        'subjectId' => array(
            'name' => 'subjectId',
            'label' => 'LBL_AGENTSTATES_SUBJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'body' => array(
            'name' => 'body',
            'label' => 'LBL_AGENTSTATES_BODY',
            'type' => 'text',
            'null' => true,
        ),
        'version' => array(
            'name' => 'version',
            'label' => 'LBL_AGENTSTATES_VERSION',
            'type' => 'int',
            'length' => '11',
            'null' => false,
            'default' => 1,
        ),
        'sessionId' => array(
            'name' => 'sessionId',
            'label' => 'LBL_AGENTSTATES_SESSION_ID',
            'type' => 'varchar',
            'length' => '100',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_AGENTSTATES_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_AGENTSTATES_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_AGENTSTATES_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_AGENTSTATES_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_AGENTSTATES_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_AGENTSTATES_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_AGENTSTATES_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'agentId' => 'index',
        'workspaceId' => 'index',
        'subjectId' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'agent' => array(
                'primaryKey' => 'agentId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agent',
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
        'agentstateBehavior'
    ),
    // Working state is the agent's own record (Agent memory contract 1.1): only the agent's user writes it. People
    // read and delete it as members of a project of the agent's workspace, since planning in one project can touch
    // the others (the workspace is copied from the agent by agentstateBehavior and never changes).
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => [
                'paths' => [
                    [
                        'localKey' => 'workspaceId',
                        'relatedModel' => 'Project',
                        'relatedKey' => 'workspaceId',
                        'projectField' => 'id',
                    ],
                ],
            ],
        ],
    ],
);

return $models;
