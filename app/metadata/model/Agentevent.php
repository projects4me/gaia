<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One thing that happened to an agent's work on an issue (Agent runtime D-001, AR-006): blocked, retried, handed
 * off, escalated or resolved, at a time, with a note. A block's report and status changes write their events
 * (AgentEvents, kinds blocked, retried, escalated, resolved); a runtime posts only a hand-off (`handed_off`), with
 * a `blockId` when it hands a blocked issue on and without one otherwise. `projectId` comes from the issue, `at` is
 * the time Gaia recorded it. Events are never changed or deleted.
 *
 * ACL: as Agentblock: users and agents read the events of their projects' issues with issue.get; the runtime kind
 * reads and posts the events of the agents it serves; the observability kind reads all.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Agentevent'] = array(
    'tableName' => 'agent_events',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_AGENT_EVENTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'issueId' => array(
            'name' => 'issueId',
            'label' => 'LBL_AGENT_EVENTS_ISSUE',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_AGENT_EVENTS_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'agentId' => array(
            'name' => 'agentId',
            'label' => 'LBL_AGENT_EVENTS_AGENT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'blockId' => array(
            'name' => 'blockId',
            'label' => 'LBL_AGENT_EVENTS_BLOCK',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'kind' => array(
            'name' => 'kind',
            'label' => 'LBL_AGENT_EVENTS_KIND',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'at' => array(
            'name' => 'at',
            'label' => 'LBL_AGENT_EVENTS_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        'note' => array(
            'name' => 'note',
            'label' => 'LBL_AGENT_EVENTS_NOTE',
            'type' => 'text',
            'null' => true,
        ),
        // The oauth client id of the runtime that posted the event (or reported its block), stamped by
        // ServiceAcl::stampCreate (Rbac D-076).
        'serviceClientId' => array(
            'name' => 'serviceClientId',
            'label' => 'LBL_AGENT_EVENTS_SERVICE_CLIENT',
            'type' => 'varchar',
            'length' => '80',
            'null' => true,
            'system' => true,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_AGENT_EVENTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_AGENT_EVENTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_AGENT_EVENTS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'issueIdAt' => array('type' => 'index', 'columns' => array('issueId', 'at')),
        'blockId' => 'index',
        'projectId' => 'index',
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
            'agent' => array(
                'primaryKey' => 'agentId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agent',
                'relatedKey' => 'id'
            ),
            'block' => array(
                'primaryKey' => 'blockId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Agentblock',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'softDeleteBehavior',
        'agenteventBehavior',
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
                'actions' => ['get', 'create'],
                'kinds' => ['runtime'],
                'filter' => "Agentevent.agentId IN (SELECT EventAgent.id FROM Gaia\\MVC\\Models\\Agent EventAgent WHERE EventAgent.deleted = false AND COALESCE(NULLIF(EventAgent.runtimeId, ''), (SELECT EventWorkspace.runtimeId FROM Gaia\\MVC\\Models\\Workspace EventWorkspace WHERE EventWorkspace.id = EventAgent.workspaceId AND EventWorkspace.deleted = false)) IN (SELECT BoundClient.id FROM Gaia\\MVC\\Models\\Serviceclient BoundClient WHERE BoundClient.deleted = false AND BoundClient.clientId = :serviceClientId:))",
                'fields' => ['issueId', 'agentId', 'blockId', 'kind', 'note'],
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
