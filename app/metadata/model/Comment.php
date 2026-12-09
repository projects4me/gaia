<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

$models['Comment'] = array(
    'tableName' => 'comments',
    'fts' => true,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_COMMENTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_COMMENTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
            'fts' => true
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_COMMENTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
            'fts' => false
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_COMMENTS_DELETED',
            'type' => 'bool',
            'storage' => 'smallint',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
        'comment' => array(
            'name' => 'comment',
            'label' => 'LBL_COMMENTS_DESCRIPTION',
            'type' => 'text',
            'null' => true,
            'fts' => false,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci'
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_COMMENTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_COMMENTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_COMMENTS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_COMMENTS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'relatedTo' => array(
            'name' => 'relatedTo',
            'label' => 'LBL_COMMENTS_RELATED_TO',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'linkedTo' => 'relatedId'
        ),
        'relatedId' => array(
            'name' => 'relatedId',
            'label' => 'LBL_COMMENTS_RELATED_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'relatedName' => array(
            'name' => 'relatedName',
            'label' => 'LBL_COMMENTS_RELATED_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'dateCreated' => 'INDEX',
        'createdUser' => 'INDEX'
    ),
    'foriegnKeys' => array(

    ) ,
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id',
            ),
            'modifiedBy' => array(
                'primaryKey' => 'modifiedUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id',
            ),
            'conversationRoom' => array(
                'primaryKey' => 'relatedId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Conversationroom',
                'relatedKey' => 'id',
                'condition' => 'Comment.relatedTo = "conversationrooms"'
            ),
            'chatRoom' => array(
                'primaryKey' => 'relatedId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Chatroom',
                'relatedKey' => 'id',
                'condition' => 'Comment.relatedTo = "chatrooms"'
            ),
            'issue' => array(
                'primaryKey' => 'relatedId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Issue',
                'relatedKey' => 'id',
                'condition' => 'Comment.relatedTo = "issues"'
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
        'mentionsBehavior'
    ),
    'mentions' => ['fields' => ['comment']],
    'acl' => [
        'groups' => ['Project', 'Conversationroom'],
        'groupKeys' => [
            'Project' => [
                'paths' => [
                    [
                        'when' => ['relatedTo' => 'issues'],
                        'relatedModel' => 'Issue',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                    [
                        'when' => ['relatedTo' => 'conversationrooms'],
                        'relatedModel' => 'Conversationroom',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                    [
                        'when' => ['relatedTo' => 'chatrooms'],
                        'relatedModel' => 'Chatroom',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                ],
            ],
            // Rows on a chat room are visible to its members only (RBAC D-083).
            'Chatroom' => [
                'paths' => [
                    [
                        'when' => ['relatedTo' => 'chatrooms'],
                        'localKey' => 'relatedId',
                    ],
                ],
            ],
        ],
        // Mnemosyne mines the comments on issues of AI-enabled projects, deleted ones included so it can drop what was deleted (D-082).
        'service' => ['actions' => ['get'], 'kinds' => ['mnemosyne'], 'filter' => "Comment.relatedTo = 'issues' AND Comment.relatedId IN (SELECT CommentIssue.id FROM Gaia\\MVC\\Models\\Issue CommentIssue WHERE CommentIssue.projectId IN (SELECT CommentProjectai.projectId FROM Gaia\\MVC\\Models\\Projectai CommentProjectai WHERE CommentProjectai.enabled = true AND CommentProjectai.deleted = false))", 'ignoreGroups' => true],
    ],
);

return $models;
