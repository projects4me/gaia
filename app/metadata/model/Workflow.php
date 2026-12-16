<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Workflow'] = array(
    'tableName' => 'workflows',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_WORKFLOWS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'name' => array(
            'name' => 'name',
            'label' => 'LBL_WORKFLOWS_NAME',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'description' => array(
            'name' => 'description',
            'label' => 'LBL_WORKFLOWS_DESCRIPTION',
            'type' => 'text',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_WORKFLOWS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'Draft',
        ),
        'scope' => array(
            'name' => 'scope',
            'label' => 'LBL_WORKFLOWS_SCOPE',
            'type' => 'text',
            'null' => true,
        ),
        'version' => array(
            'name' => 'version',
            'label' => 'LBL_WORKFLOWS_VERSION',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // Whether runs of other workflows may start this one (Workflows D-003). The column default keeps workflows
        // from before this field cascading; workflowBehavior makes a new workflow false.
        'allowWorkflowTriggers' => array(
            'name' => 'allowWorkflowTriggers',
            'label' => 'LBL_WORKFLOWS_ALLOW_WORKFLOW_TRIGGERS',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 1,
        ),
        // How often this workflow may start again in a chain it is already in; 0 = never (Workflows D-003).
        'selfTriggerLimit' => array(
            'name' => 'selfTriggerLimit',
            'label' => 'LBL_WORKFLOWS_SELF_TRIGGER_LIMIT',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // business or integration_flow (Workflows D-005): set on create, never changed. The column default makes
        // existing workflows business; writing an integration flow needs workspace.update (workflowKindBehavior).
        'kind' => array(
            'name' => 'kind',
            'label' => 'LBL_WORKFLOWS_KIND',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'default' => 'business',
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_WORKFLOWS_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'ownerId' => array(
            'name' => 'ownerId',
            'label' => 'LBL_WORKFLOWS_OWNER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_WORKFLOWS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_WORKFLOWS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_WORKFLOWS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_WORKFLOWS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_WORKFLOWS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_WORKFLOWS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        // Limits D-002: this record's overrides of the limits catalog, a JSON object of key => number;
        // null overrides nothing. limitsBehavior validates it and needs workspace.update to change it.
        'limits' => array(
            'name' => 'limits',
            'label' => 'LBL_WORKFLOWS_LIMITS',
            'type' => 'text',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_WORKFLOWS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'status' => 'index',
        'kind' => 'index',
        'ownerId' => 'index',
        'workspaceId' => 'index',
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
                'relatedModel' => '\Gaia\MVC\Models\Workspace',
                'relatedKey' => 'id'
            ),
            'owner' => array(
                'primaryKey' => 'ownerId',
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
        'hasMany' => array(
            'nodes' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflownode',
                'relatedKey' => 'workflowId'
            ),
            'edges' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowedge',
                'relatedKey' => 'workflowId'
            ),
            'references' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowreference',
                'relatedKey' => 'workflowId'
            ),
            'versions' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowversion',
                'relatedKey' => 'workflowId'
            ),
        ),
    ),
    'behaviors' => array(
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'softDeleteBehavior',
        'workflowKindBehavior',
        'limitsBehavior',
        'workflowBehavior',
        'workflowWorkspaceBehavior'
    ),
);

return $models;
