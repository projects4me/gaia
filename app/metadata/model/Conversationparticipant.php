<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

// A person in a direct or group thread (Conversationroom). projectId is
// copied from the room by conversationParticipantBehavior, never taken from
// the client.
$models['Conversationparticipant'] = array(
    'tableName' => 'conversation_participants',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'conversationRoomId' => array(
            'name' => 'conversationRoomId',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_CONVERSATION_ROOM_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'userId' => array(
            'name' => 'userId',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_USER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_PROJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_CONVERSATION_PARTICIPANTS_DELETED',
            'type' => 'bool',
            'storage' => 'smallint',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'conversationRoomId' => 'index',
        'userId' => 'index',
        'projectId' => 'index',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'conversationroom' => array(
                'primaryKey' => 'conversationRoomId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Conversationroom',
                'relatedKey' => 'id',
            ),
            'user' => array(
                'primaryKey' => 'userId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id',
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
    ),
    'behaviors' => array(
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'conversationParticipantBehavior',
        'softDeleteBehavior',
    ),
    // Scoped by the room's project; the room named in a write must be in a
    // project the writer can read.
    'acl' => [
        'group' => true,
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'references' => [
            'conversationRoomId' => [
                'relatedModel' => 'Conversationroom',
                'relatedKey' => 'id',
                'projectField' => 'projectId',
            ],
        ],
    ],
);

return $models;
