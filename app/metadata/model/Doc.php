<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Doc'] = array(
    'tableName' => 'doc',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_DOC_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_DOC_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'title' => array(
            'name' => 'title',
            'label' => 'LBL_DOC_TITLE',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'ownerId' => array(
            'name' => 'ownerId',
            'label' => 'LBL_DOC_OWNER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'locked' => array(
            'name' => 'locked',
            'label' => 'LBL_DOC_LOCKED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
        ),
        'aiMode' => array(
            'name' => 'aiMode',
            'label' => 'LBL_DOC_AI_MODE',
            'type' => 'varchar',
            'length' => '20',
            'null' => true,
            'default' => 'asked',
        ),
        'aiOpenPerPerson' => array(
            'name' => 'aiOpenPerPerson',
            'label' => 'LBL_DOC_AI_OPEN_PER_PERSON',
            'type' => 'int',
            'null' => true,
        ),
        'aiExpiryMinutes' => array(
            'name' => 'aiExpiryMinutes',
            'label' => 'LBL_DOC_AI_EXPIRY_MINUTES',
            'type' => 'int',
            'null' => true,
        ),
        'aiDailyBudgetUsd' => array(
            'name' => 'aiDailyBudgetUsd',
            'label' => 'LBL_DOC_AI_DAILY_BUDGET_USD',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_DOC_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_DOC_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_DOC_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_DOC_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_DOC_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_DOC_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_DOC_DELETED',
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
        'ownerId' => 'INDEX',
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
            'content' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doccontent',
                'relatedKey' => 'docId'
            ),
        ),
        'hasMany' => array(
            'tagged' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Tagged',
                'relatedKey' => 'relatedId',
                'condition' => 'tagged.relatedTo = "doc"'
            ),
            // Docs D-018: links out of this doc, and links into it.
            'outgoingLinks' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doclink',
                'relatedKey' => 'sourceDocId',
                'condition' => 'outgoingLinks.deleted = "0"'
            ),
            'backlinks' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Doclink',
                'relatedKey' => 'targetDocId',
                'condition' => 'backlinks.deleted = "0"'
            ),
        ),
        'hasManyToMany' => array(
            'tag' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Tagged',
                'rhsKey' => 'relatedId',
                'lhsKey' => 'tagId',
                'secondaryModel' => '\\Gaia\\MVC\\Models\\Tag',
                'secondaryKey' => 'id',
                'condition' => 'tagTagged.relatedTo = "doc"'
            )
        ),
    ),
    'behaviors' => array(
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'softDeleteBehavior',
        'docBehavior'
    ),
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        // Ares reads a doc's aiMode through its service identity, only in projects whose AI is switched on
        // (Docs D-013, rbac D-066).
        'service' => [[
            'actions' => ['get'],
            'kinds' => ['ares'],
            'filter' => "Doc.deleted = false AND Doc.projectId IN (SELECT DocProjectai.projectId FROM Gaia\\MVC\\Models\\Projectai DocProjectai WHERE DocProjectai.enabled = true AND DocProjectai.deleted = false)",
            'ignoreGroups' => true,
        ], [
            // Mnemosyne also reads deleted docs (D-082).
            'actions' => ['get'],
            'kinds' => ['mnemosyne'],
            'filter' => "Doc.projectId IN (SELECT DocProjectai.projectId FROM Gaia\\MVC\\Models\\Projectai DocProjectai WHERE DocProjectai.enabled = true AND DocProjectai.deleted = false)",
            'ignoreGroups' => true,
        ]],
    ],
);

return $models;
