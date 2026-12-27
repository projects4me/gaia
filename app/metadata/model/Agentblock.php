<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One block of an agent's work on an issue (Agent runtime D-001, AR-006): what stopped it, at which step, how often
 * it recurred, and how it was resolved. Its events (Agentevent) tell the story, so "why was this issue blocked, for
 * how long and what unblocked it" is one read: `GET /agentblock?query=((Agentblock.issueId : X))&rels=events`.
 *
 * A runtime reports a block with `POST` (issueId, agentId, step, signature, reason, detail, blockerIssueId) for an
 * agent it serves; agentblockBehavior derives the rest (projectId from the issue, signatureHash, status open, the
 * times) and writes a `blocked` event. A report that repeats an open block (same issue and signature hash, status not
 * resolved) updates that block instead of adding a row (Agentblock::save). The runtime moves the status with `PATCH`
 * (status, nextRetryAt, resolution, resolvedByIssueId, reason, detail, blockerIssueId); each move writes its event
 * in the same transaction (AgentBlockLifecycle). `class` is the one the runtime sent or the one BlockClassifier gives (D-002).
 *
 * ACL: users and agents only read (`users` get), the blocks of their projects' issues with issue.get; the runtime
 * kind reads, creates and updates the blocks of the agents it serves (Rbac D-073, D-080); the observability kind
 * reads all. No one deletes (no DELETE route).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Agentblock'] = array(
    'tableName' => 'agent_blocks',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_AGENT_BLOCKS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'issueId' => array(
            'name' => 'issueId',
            'label' => 'LBL_AGENT_BLOCKS_ISSUE',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_AGENT_BLOCKS_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'agentId' => array(
            'name' => 'agentId',
            'label' => 'LBL_AGENT_BLOCKS_AGENT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'step' => array(
            'name' => 'step',
            'label' => 'LBL_AGENT_BLOCKS_STEP',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'class' => array(
            'name' => 'class',
            'label' => 'LBL_AGENT_BLOCKS_CLASS',
            'type' => 'varchar',
            'length' => '20',
            'null' => true,
        ),
        'signature' => array(
            'name' => 'signature',
            'label' => 'LBL_AGENT_BLOCKS_SIGNATURE',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'signatureHash' => array(
            'name' => 'signatureHash',
            'label' => 'LBL_AGENT_BLOCKS_SIGNATURE_HASH',
            'type' => 'varchar',
            'length' => '64',
            'null' => false,
        ),
        'reason' => array(
            'name' => 'reason',
            'label' => 'LBL_AGENT_BLOCKS_REASON',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'detail' => array(
            'name' => 'detail',
            'label' => 'LBL_AGENT_BLOCKS_DETAIL',
            'type' => 'text',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_AGENT_BLOCKS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'retryCount' => array(
            'name' => 'retryCount',
            'label' => 'LBL_AGENT_BLOCKS_RETRY_COUNT',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        'firstBlockedAt' => array(
            'name' => 'firstBlockedAt',
            'label' => 'LBL_AGENT_BLOCKS_FIRST_BLOCKED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'lastBlockedAt' => array(
            'name' => 'lastBlockedAt',
            'label' => 'LBL_AGENT_BLOCKS_LAST_BLOCKED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'nextRetryAt' => array(
            'name' => 'nextRetryAt',
            'label' => 'LBL_AGENT_BLOCKS_NEXT_RETRY_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'resolvedAt' => array(
            'name' => 'resolvedAt',
            'label' => 'LBL_AGENT_BLOCKS_RESOLVED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'resolution' => array(
            'name' => 'resolution',
            'label' => 'LBL_AGENT_BLOCKS_RESOLUTION',
            'type' => 'varchar',
            'length' => '20',
            'null' => true,
        ),
        'resolvedByIssueId' => array(
            'name' => 'resolvedByIssueId',
            'label' => 'LBL_AGENT_BLOCKS_RESOLVED_BY_ISSUE',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'blockerIssueId' => array(
            'name' => 'blockerIssueId',
            'label' => 'LBL_AGENT_BLOCKS_BLOCKER_ISSUE',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        // The oauth client id of the runtime that reported the block, stamped by ServiceAcl::stampCreate (Rbac D-076).
        'serviceClientId' => array(
            'name' => 'serviceClientId',
            'label' => 'LBL_AGENT_BLOCKS_SERVICE_CLIENT',
            'type' => 'varchar',
            'length' => '80',
            'null' => true,
            'system' => true,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_AGENT_BLOCKS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_AGENT_BLOCKS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_AGENT_BLOCKS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'issueIdStatus' => array('type' => 'index', 'columns' => array('issueId', 'status')),
        'signatureHashFirstBlockedAt' => array('type' => 'index', 'columns' => array('signatureHash', 'firstBlockedAt')),
        'projectId' => 'index',
        'agentId' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'issue' => array(
                'primaryKey' => 'issueId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Issue',
                'relatedKey' => 'id'
            ),
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id'
            ),
            'agent' => array(
                'primaryKey' => 'agentId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agent',
                'relatedKey' => 'id'
            ),
            'resolvedByIssue' => array(
                'primaryKey' => 'resolvedByIssueId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Issue',
                'relatedKey' => 'id'
            ),
            'blockerIssue' => array(
                'primaryKey' => 'blockerIssueId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Issue',
                'relatedKey' => 'id'
            ),
        ),
        'hasMany' => array(
            'events' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agentevent',
                'relatedKey' => 'blockId',
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'softDeleteBehavior',
        'agentblockBehavior',
    ),
    'acl' => [
        'users' => ['get'],
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'permissions' => [
            'get' => 'issue.get',
        ],
        'service' => [
            [
                'actions' => ['get', 'create', 'update'],
                'kinds' => ['runtime'],
                'filter' => "Agentblock.agentId IN (SELECT BlockAgent.id FROM Gaia\\MVC\\Models\\Agent BlockAgent WHERE BlockAgent.deleted = false AND COALESCE(NULLIF(BlockAgent.runtimeId, ''), (SELECT BlockWorkspace.runtimeId FROM Gaia\\MVC\\Models\\Workspace BlockWorkspace WHERE BlockWorkspace.id = BlockAgent.workspaceId AND BlockWorkspace.deleted = false)) IN (SELECT BoundClient.id FROM Gaia\\MVC\\Models\\Serviceclient BoundClient WHERE BoundClient.deleted = false AND BoundClient.clientId = :serviceClientId:))",
                'fields' => [
                    'issueId', 'agentId', 'step', 'signature', 'class', 'reason', 'detail', 'blockerIssueId',
                    'status', 'nextRetryAt', 'resolution', 'resolvedByIssueId',
                ],
                'ignoreGroups' => true,
            ],
            [
                'actions' => ['get'],
                'kinds' => ['observability'],
                'ignoreGroups' => true,
            ],
        ],
    ],
);

return $models;
