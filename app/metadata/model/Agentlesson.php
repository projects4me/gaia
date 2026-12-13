<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Agentlesson'] = array(
    'tableName' => 'agentlessons',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_AGENTLESSONS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'agentId' => array(
            'name' => 'agentId',
            'label' => 'LBL_AGENTLESSONS_AGENT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_AGENTLESSONS_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'kind' => array(
            'name' => 'kind',
            'label' => 'LBL_AGENTLESSONS_KIND',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'text' => array(
            'name' => 'text',
            'label' => 'LBL_AGENTLESSONS_TEXT',
            'type' => 'text',
            'null' => false,
        ),
        'evidence' => array(
            'name' => 'evidence',
            'label' => 'LBL_AGENTLESSONS_EVIDENCE',
            'type' => 'text',
            'null' => false,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_AGENTLESSONS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'candidate',
        ),
        'weight' => array(
            'name' => 'weight',
            'label' => 'LBL_AGENTLESSONS_WEIGHT',
            'type' => 'int',
            'length' => '11',
            'null' => true,
            'default' => 0,
        ),
        'mergedInto' => array(
            'name' => 'mergedInto',
            'label' => 'LBL_AGENTLESSONS_MERGED_INTO',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_AGENTLESSONS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_AGENTLESSONS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_AGENTLESSONS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_AGENTLESSONS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_AGENTLESSONS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_AGENTLESSONS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_AGENTLESSONS_DELETED',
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
        'agentlessonBehavior'
    ),
    // A lesson is the agent's own record (Agent memory contract 1.2): its user proposes candidates, people edit and
    // retire them as members of a project of the agent's workspace (copied from the agent by agentlessonBehavior and
    // never changed), like Agentstate (decisions D-010).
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
