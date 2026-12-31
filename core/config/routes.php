<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * These are the default routes defined by Foundation. These routes can be
 * extended or overwriten via the application through /config/routes.
 *
 * This file will always be loaded by Foundation\Mvc\Router and includes the
 * routes required by the framework thus it is advised that these are not
 * overwritten but extended.
 *
 * Extending the routes is very easy, this file declares the array for routes
 * by $routes = new array() funtion. It is recommended that the extension is done by
 * using the notation $routes['new_route'] => array(..properties..)
 */

/**
 * Each route must define the following
 *  - path  (optional for system && required for app and rest)
 *  - controller (required)
 *  - action (required)
 *  - type (required | possible values - app, system, rest)
 *  - method (optional)
 *  - parameters (optional,multiple)
 */

$config['routes'] = array(
    'rest' => array(
        'v1' => array(
            'activity' => array(
                'path' => '/api/:version/activity',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'comment' => array(
                'path' => '/api/:version/comment',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'conversationroom' => array(
                'path' => '/api/:version/conversationroom',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'conversationroomcount' => array(
                'path' => '/api/:version/conversationroomcount',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'chatroom' => array(
                'path' => '/api/:version/chatroom',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'converser' => array(
                'path' => '/api/:version/converser',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'forgetpassword' => array(
                'path' => '/api/:version/forgetpassword',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'projectai' => array(
                'path' => '/api/:version/projectai',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'doc' => array(
                'path' => '/api/:version/doc',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'doccontent' => array(
                'path' => '/api/:version/doccontent',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'docassist' => array(
                'path' => '/api/:version/docassist',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'docassistdecision' => array(
                'path' => '/api/:version/docassistdecision',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'docassisttotal' => array(
                'path' => '/api/:version/docassisttotal',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'docaioptout' => array(
                'path' => '/api/:version/docaioptout',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'DELETE',
                ),
                'identifier' => 'id',
            ),
            'docversion' => array(
                'path' => '/api/:version/docversion',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'docversionstate' => array(
                'path' => '/api/:version/docversionstate',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'idea' => array(
                'path' => '/api/:version/idea',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'ideamessage' => array(
                'path' => '/api/:version/ideamessage',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'ideaplan' => array(
                'path' => '/api/:version/ideaplan',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'ideaplanissue' => array(
                'path' => '/api/:version/ideaplanissue',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentlesson' => array(
                'path' => '/api/:version/agentlesson',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentstate' => array(
                'path' => '/api/:version/agentstate',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'doclink' => array(
                'path' => '/api/:version/doclink',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'issuelink' => array(
                'path' => '/api/:version/issuelink',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'repository' => array(
                'path' => '/api/:version/repository',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'workspace' => array(
                'path' => '/api/:version/workspace',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'workspacemember' => array(
                'path' => '/api/:version/workspacemember',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workspacemilestone' => array(
                'path' => '/api/:version/workspacemilestone',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workflowreference' => array(
                'path' => '/api/:version/workflowreference',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workflowactorstep' => array(
                'path' => '/api/:version/workflowactorstep',
                'allowedMethods' => array(
                    'GET',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'workflowevent' => array(
                'path' => '/api/:version/workflowevent',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'integrationconnector' => array(
                'path' => '/api/:version/integrationconnector',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'issuepriority' => array(
                'path' => '/api/:version/issuepriority',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workflowrun' => array(
                'path' => '/api/:version/workflowrun',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'job' => array(
                'path' => '/api/:version/job',
                'allowedMethods' => array(
                    'GET',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'jobattempt' => array(
                'path' => '/api/:version/jobattempt',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workflowrunstep' => array(
                'path' => '/api/:version/workflowrunstep',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'runtoken' => array(
                'path' => '/api/:version/runtoken',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'workflowedge' => array(
                'path' => '/api/:version/workflowedge',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'workflownode' => array(
                'path' => '/api/:version/workflownode',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'workflow' => array(
                'path' => '/api/:version/workflow',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'integrationdelivery' => array(
                'path' => '/api/:version/integrationdelivery',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'integrationlink' => array(
                'path' => '/api/:version/integrationlink',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'integrationconnection' => array(
                'path' => '/api/:version/integrationconnection',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'integrationconnectiontest' => array(
                'path' => '/api/:version/integrationconnectiontest',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'integrationoptionlist' => array(
                'path' => '/api/:version/integrationoptionlist',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'integrationfieldlist' => array(
                'path' => '/api/:version/integrationfieldlist',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'integrationinbox' => array(
                'path' => '/api/:version/integrationinbox',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'integrationwebhook' => array(
                'path' => '/api/:version/integrationwebhook',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'DELETE',
                ),
                'identifier' => 'id',
            ),
            'integrationhook' => array(
                'path' => '/api/:version/integrationhook',
                'allowedMethods' => array(
                    'POST',
                    'HEAD',
                ),
                'identifier' => 'id',
            ),
            'capacitycalibration' => array(
                'path' => '/api/:version/capacitycalibration',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'workflowdryrun' => array(
                'path' => '/api/:version/workflowdryrun',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'agentblock' => array(
                'path' => '/api/:version/agentblock',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentevent' => array(
                'path' => '/api/:version/agentevent',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'capacityestimate' => array(
                'path' => '/api/:version/capacityestimate',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'workflowversion' => array(
                'path' => '/api/:version/workflowversion',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'agenttool' => array(
                'path' => '/api/:version/agenttool',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentskill' => array(
                'path' => '/api/:version/agentskill',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'tool' => array(
                'path' => '/api/:version/tool',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'toolserver' => array(
                'path' => '/api/:version/toolserver',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'useridentity' => array(
                'path' => '/api/:version/useridentity',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'skill' => array(
                'path' => '/api/:version/skill',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentcredential' => array(
                'path' => '/api/:version/agentcredential',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'serviceclient' => array(
                'path' => '/api/:version/serviceclient',
                'allowedMethods' => array(
                    'GET',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'serviceenrollment' => array(
                'path' => '/api/:version/serviceenrollment',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'serviceenrollmenttoken' => array(
                'path' => '/api/:version/serviceenrollmenttoken',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'DELETE',
                ),
                'identifier' => 'id',
            ),
            'agent' => array(
                'path' => '/api/:version/agent',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'agentspec' => array(
                'path' => '/api/:version/agentspec',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'issue' => array(
                'path' => '/api/:version/issue',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'issuetype' => array(
                'path' => '/api/:version/issuetype',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'membership' => array(
                'path' => '/api/:version/membership',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'milestone' => array(
                'path' => '/api/:version/milestone',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'mention' => array(
                'path' => '/api/:version/mention',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'timelog' => array(
                'path' => '/api/:version/timelog',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'role' => array(
                'path' => '/api/:version/role',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'userrole' => array(
                'path' => '/api/:version/userrole',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'project' => array(
                'path' => '/api/:version/project',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'user' => array(
                'path' => '/api/:version/user',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'userqualification' => array(
                'path' => '/api/:version/userqualification',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'userskill' => array(
                'path' => '/api/:version/userskill',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'permission' => array(
                'path' => '/api/:version/permission',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'token' => array(
                'path' => '/api/:version/token',
                'allowedMethods' => array(
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'introspect' => array(
                'path' => '/api/:version/introspect',
                'allowedMethods' => array(
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'tag' => array(
                'path' => '/api/:version/tag',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'clocktick' => array(
                'path' => '/api/:version/clocktick',
                'allowedMethods' => array(
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'runtimehealth' => array(
                'path' => '/api/:version/runtimehealth',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                ),
                'identifier' => 'id',
            ),
            'runtimelane' => array(
                'path' => '/api/:version/runtimelane',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'runattention' => array(
                'path' => '/api/:version/runattention',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'runtimeoverdue' => array(
                'path' => '/api/:version/runtimeoverdue',
                'allowedMethods' => array(
                    'GET',
                ),
                'identifier' => 'id',
            ),
            'savedsearch' => array(
                'path' => '/api/:version/savedsearch',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'tagged' => array(
                'path' => '/api/:version/tagged',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'DELETE',
                ),
                'identifier' => 'id',
            ),
            'wiki' => array(
                'path' => '/api/:version/wiki',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'vote' => array(
                'path' => '/api/:version/vote',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'upload' => array(
                'path' => '/api/:version/upload',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'badge' => array(
                'path' => '/api/:version/badge',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH'
                ),
                'identifier' => 'id'
            ),
            'scoreboard' => array(
                'path' => '/api/:version/scoreboard',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH'
                ),
                'identifier' => 'id'
            ),
            'issuestatus' => array(
                'path' => '/api/:version/issuestatus',
                'allowedMethods' => array(
                    'GET',
                    'POST',
                    'PUT',
                    'DELETE',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'userimage' => array(
                'path' => '/api/:version/userimage',
                'allowedMethods' => array(
                    'POST'
                ),
                'identifier' => 'id'
            ),
            'setting' => array(
                'path' => '/api/:version/setting',
                'allowedMethods' => array(
                    'GET',
                    'PATCH',
                ),
                'identifier' => 'id',
            ),
            'systemsetting' => [
                'path' => '/api/:version/systemsetting',
                'allowedMethods' => [
                    'GET'
                ],
                'identifier' => 'id'
            ],
            'resetpassword' => [
                'path' => '/api/:version/resetpassword',
                'allowedMethods' => [
                    'GET',
                    'PATCH'
                ],
                'identifier' => 'id'
            ],
            'systemnotification' => [
                'path' => '/api/:version/systemnotification',
                'allowedMethods' => [
                    'GET',
                ],
            ],
            'systemnotificationrecipient' => [
                'path' => '/api/:version/systemnotificationrecipient',
                'allowedMethods' => [
                    'GET',
                    'PATCH',
                    'POST'
                ],
                'identifier' => 'id'
            ],
            'issueplanning' => [
                'path' => '/api/:version/issueplanning',
                'allowedMethods' => [
                    'POST'
                ],
                'identifier' => 'id'
            ],
            'issuewatcher' => [
                'path' => '/api/:version/issuewatcher',
                'allowedMethods' => [
                    'POST',
                    'PATCH',
                ],
            ],
            'milestoneoverview' => [
                'path' => '/api/:version/milestoneoverview',
                'allowedMethods' => [
                    'GET',
                ],
                'identifier' => 'id'
            ],
            'bulk' => [
                'path' => '/api/:version/bulk',
                'allowedMethods' => [
                    'POST',
                ],
            ],
            'search' => [
                'path' => '/api/:version/search',
                'allowedMethods' => [
                    'GET',
                ],
            ],
            'searchpending' => [
                'path' => '/api/:version/searchpending',
                'allowedMethods' => [
                    'GET',
                ],
            ]
        )
    ),
    'app' => array(
        'index' => array(
            'path' => '/',
            'controller' => 'index',
            'action' => 'index',
        ),
        'image' => array(

            'path' => '/image',
            'controller' => 'userimage',
            'action' => 'get',
        ),
        'translations' => array(
            'path' => '/translations',
            'controller' => 'translation',
            'action' => 'list',
        ),
        'translation' => array(
            'path' => '/translations/{locale}',
            'controller' => 'translation',
            'action' => 'get',
        ),
        'download' => array(
            'path' => '/download',
            'controller' => 'download',
            'action' => 'get',
        ),
        'preview' => array(
            'path' => '/preview',
            'controller' => 'preview',
            'action' => 'get',
        )
    ),
    'system' => array(
        'not_found' => array(
            'controller' => 'error',
            'action' => 'not_found',
        ),
        'default' => array(
            'controller' => 'index',
            'action' => 'index',
        )
    )
);
/**/

return $config;
