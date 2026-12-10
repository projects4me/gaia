<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

// A direct or group thread of a project. Its people are Conversers; the
// first ones are added by ThreadParticipantsComponent after create.
$models['Chatroom'] = array(
    'tableName' => 'chat_rooms',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_CHAT_ROOMS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'subject' => array(
            'name' => 'subject',
            'label' => 'LBL_CHAT_ROOMS_SUBJECT',
            'type' => 'text',
            'null' => false,
            'fts' => true
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_CHAT_ROOMS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
            'fts' => true
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_CHAT_ROOMS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
            'fts' => true
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_CHAT_ROOMS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_CHAT_ROOMS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'modifiedUser' => array(
            'name' => 'modifiedUser',
            'label' => 'LBL_CHAT_ROOMS_MODIFIED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'modifiedUserName' => array(
            'name' => 'modifiedUserName',
            'label' => 'LBL_CHAT_ROOMS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'modifiedUser'
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_CHAT_ROOMS_DELETED',
            'type' => 'bool',
            'storage' => 'smallint',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_CHAT_ROOMS_MODIFIED_USER_NAME',
            'type' => 'varchar',
            'length' => '15',
            'null' => false,
            'fts' => true
        ),
        'type' => array(
            'name' => 'type',
            'label' => 'LBL_CHAT_ROOMS_TYPE',
            'type' => 'varchar',
            'length' => '15',
            'null' => false,
            'fts' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_CHAT_ROOMS_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        // direct or group (see ThreadRoomRules); set on create only.
        'roomType' => array(
            'name' => 'roomType',
            'label' => 'LBL_CHAT_ROOMS_ROOM_TYPE',
            'type' => 'varchar',
            'length' => '15',
            'null' => false,
            'fts' => true
        ),
        // The issue the thread is about, if any.
        'issueId' => array(
            'name' => 'issueId',
            'label' => 'LBL_CHAT_ROOMS_ISSUE',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        // The other person of a direct room, set on create only.
        'directUserId' => array(
            'name' => 'directUserId',
            'label' => 'LBL_CHAT_ROOMS_DIRECT_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        // The two user ids of a direct room, sorted and joined with ':'.
        // Set by chatRoomBehavior, never by the client.
        'directKey' => array(
            'name' => 'directKey',
            'label' => 'LBL_CHAT_ROOMS_DIRECT_KEY',
            'type' => 'varchar',
            'length' => '80',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'projectId' => 'index',
        'directKey' => 'index',
        // Backstop to the advisory lock: one live direct room per pair of people
        // in a project (agaia-5466).
        'projectId_directKey' => array(
            'type' => 'unique',
            'columns' => array('projectId', 'directKey'),
            'where' => '"directKey" IS NOT NULL AND "directKey" <> \'\' AND deleted = 0',
        ),
    ),
    'foriegnKeys' => array(

    ) ,
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id',
            ),
            'issue' => array(
                'primaryKey' => 'issueId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Issue',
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
            'directUser' => array(
                'primaryKey' => 'directUserId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
        'hasMany' => array(
            'participants' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Converser',
                'relatedKey' => 'chatRoomId',
            ),
            'comments' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Comment',
                'relatedKey' => 'relatedId',
                'condition' => 'comments.relatedTo = "chatrooms"'
            ),
        ),
        'hasManyToMany' => array(
            'participantUsers' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Converser',
                'rhsKey' => 'chatRoomId',
                'lhsKey' => 'userId',
                'secondaryModel' => '\\Gaia\\MVC\\Models\\User',
                'secondaryKey' => 'id',
                'condition' => 'participantUsersConverser.deleted = 0'
            ),
            'ownedby' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Converser',
                'rhsKey' => 'chatRoomId',
                'lhsKey' => 'userId',
                'secondaryModel' => '\\Gaia\\MVC\\Models\\User',
                'secondaryKey' => 'id',
                'condition' => 'Chatroom.createdUser = ownedbyConverser.userId AND ownedbyConverser.deleted = 0'
            ),
            'conversers' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Converser',
                'rhsKey' => 'chatRoomId',
                'lhsKey' => 'userId',
                'secondaryModel' => '\\Gaia\\MVC\\Models\\User',
                'secondaryKey' => 'id',
                'condition' => 'Chatroom.createdUser != conversersConverser.userId AND conversersConverser.deleted = 0'
            ),
        ),
    ),
    'behaviors' => array(
        'auditBehavior',
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'modifiedUserBehavior',
        'chatRoomBehavior',
        'softDeleteBehavior'
    ),
    // A chat room is a members-only group: its Conversers see it and everything
    // under it, nobody else, admins included. chatroom.get is Members or None
    // (RBAC D-083).
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => 'projectId',
        ],
        'group' => true,
        'membership' => [
            'model' => 'Converser',
            'groupKey' => 'chatRoomId',
            'userKey' => 'userId',
        ],
    ],
);

return $models;
