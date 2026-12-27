<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * An agent is a users row (users.type = Agent) extended 1:1 by an agents row
 * (Class Table Inheritance). The user carries the identity (name, email,
 * accountStatus, roles, memberships); the agent carries the runtime config.
 */
$models['Agent'] = array(
    'tableName' => 'agents',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_AGENTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'userId' => array(
            'name' => 'userId',
            'label' => 'LBL_AGENTS_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'name' => array(
            'name' => 'name',
            'label' => 'LBL_AGENTS_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
        ),
        'purpose' => array(
            'name' => 'purpose',
            'label' => 'LBL_AGENTS_PURPOSE',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_AGENTS_WORKSPACE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        // The agent's own runtime client (kind runtime or ares), serving it in
        // place of its workspace's runtime (RBAC D-080). Empty: the workspace's.
        'runtimeId' => array(
            'name' => 'runtimeId',
            'label' => 'LBL_AGENTS_RUNTIME_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        // The agent is the AI (doc assist) agent of every project of its
        // workspace: Gaia keeps their Projectai rows in step (Docs D-019).
        // At most one live agent per workspace has it on.
        'aiAllProjects' => array(
            'name' => 'aiAllProjects',
            'label' => 'LBL_AGENTS_AI_ALL_PROJECTS',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
        ),
        'sponsorId' => array(
            'name' => 'sponsorId',
            'label' => 'LBL_AGENTS_SPONSOR',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'rolePrompt' => array(
            'name' => 'rolePrompt',
            'label' => 'LBL_AGENTS_ROLE_PROMPT',
            'type' => 'text',
            'null' => true,
        ),
        'modelConfig' => array(
            'name' => 'modelConfig',
            'label' => 'LBL_AGENTS_MODEL_CONFIG',
            'type' => 'text',
            'null' => true,
        ),
        'maxTurns' => array(
            'name' => 'maxTurns',
            'label' => 'LBL_AGENTS_MAX_TURNS',
            'type' => 'int',
            'null' => true,
        ),
        'maxRunsPerIssue' => array(
            'name' => 'maxRunsPerIssue',
            'label' => 'LBL_AGENTS_MAX_RUNS_PER_ISSUE',
            'type' => 'int',
            'null' => true,
        ),
        'permissionMode' => array(
            'name' => 'permissionMode',
            'label' => 'LBL_AGENTS_PERMISSION_MODE',
            'type' => 'varchar',
            'length' => '25',
            'null' => true,
        ),
        // JSON list of permission patterns a runtime may act with for this
        // agent (agent-delegation grant, D-067). Empty: never delegated.
        'delegationScopes' => array(
            'name' => 'delegationScopes',
            'label' => 'LBL_AGENTS_DELEGATION_SCOPES',
            'type' => 'text',
            'null' => true,
        ),
        // JSON list of permission rules (`Tool` or `Tool(pattern)`) the runtime
        // lets this agent run without a prompt (Runtime D-019).
        'allowedCommands' => array(
            'name' => 'allowedCommands',
            'label' => 'LBL_AGENTS_ALLOWED_COMMANDS',
            'type' => 'text',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_AGENTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_AGENTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_AGENTS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_AGENTS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_AGENTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_AGENTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_AGENTS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'userId' => 'unique',
        'sponsorId' => 'index',
        'workspaceId' => 'index',
        'runtimeId' => 'index',
        // One AI-for-all-projects agent per workspace, also under a race.
        'live_aiAllProjects_workspaceId' => array(
            'type' => 'unique',
            'columns' => array('workspaceId'),
            'where' => '"aiAllProjects" = true AND deleted = false',
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'user' => array(
                'primaryKey' => 'userId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
            'workspace' => array(
                'primaryKey' => 'workspaceId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workspace',
                'relatedKey' => 'id'
            ),
            'sponsor' => array(
                'primaryKey' => 'sponsorId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
            'runtime' => array(
                'primaryKey' => 'runtimeId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Serviceclient',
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
            'toolGrants' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agenttool',
                'relatedKey' => 'agentId',
            ),
            'agentSkills' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\Gaia\MVC\Models\Agentskill',
                'relatedKey' => 'agentId',
            ),
            'workflowReferences' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowreference',
                'relatedKey' => 'entityId',
                'condition' => 'workflowReferences.entityType = "Agent"'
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
        'agentConfigBehavior',
        'agentWorkspaceBehavior',
        'agentRuntimeBehavior',
        'agentAiCoverageBehavior'
    ),
    'acl' => [
        // Record scope by sponsor, declared the same way as Userrole's.
        'assignment' => [
            'field' => 'sponsorId',
            'condition' => 'Agent.sponsorId=:userId:'
        ],
        // Runtimes (and Ares) read the agents they serve: bound to them, or without a binding of their own and in
        // their bound workspaces (D-066, D-069, D-074, D-080); `agentspec` follows this opt-in (ServiceAccess::VIEWS).
        'service' => [
            'actions' => ['get'],
            'kinds' => ['runtime', 'ares'],
            'filter' => "COALESCE(NULLIF(Agent.runtimeId, ''), (SELECT AgentWorkspace.runtimeId FROM Gaia\\MVC\\Models\\Workspace AgentWorkspace WHERE AgentWorkspace.id = Agent.workspaceId AND AgentWorkspace.deleted = false)) IN (SELECT BoundClient.id FROM Gaia\\MVC\\Models\\Serviceclient BoundClient WHERE BoundClient.deleted = false AND BoundClient.clientId = :serviceClientId:) AND Agent.deleted = false AND Agent.delegationScopes IS NOT NULL AND Agent.delegationScopes <> '' AND Agent.delegationScopes <> '[]' AND Agent.userId IN (SELECT DelegableUser.id FROM Gaia\\MVC\\Models\\User DelegableUser WHERE DelegableUser.deleted = 0 AND DelegableUser.type = 'agent' AND LOWER(DelegableUser.accountStatus) IN ('active', 'invited'))",
        ],
    ],
);

return $models;
