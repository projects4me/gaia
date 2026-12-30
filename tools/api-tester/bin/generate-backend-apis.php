#!/usr/bin/env php
<?php

/**
 * Generate backend-truth API catalog from backend docs only:
 * - core/config/routes.php  (resource × allowed methods)
 * - app/metadata/model/*.php (required writable fields → request bodies)
 *
 * No frontend overlay. Syncs sources/server-routes/routes.v1.json.
 */

$root = dirname(__DIR__, 3);
$toolRoot = dirname(__DIR__);
$routesConfig = include $root . '/core/config/routes.php';
$routesSnapshotPath = $toolRoot . '/sources/server-routes/routes.v1.json';
$backendPath = $toolRoot . '/apis/backend.json';
$metadataDir = $root . '/app/metadata/model';

if (empty($routesConfig['routes']['rest']['v1']) || !is_array($routesConfig['routes']['rest']['v1'])) {
    fwrite(STDERR, "No rest.v1 routes found in core/config/routes.php\n");
    exit(1);
}

$routeResources = [];
foreach ($routesConfig['routes']['rest']['v1'] as $resource => $cfg) {
    $methods = isset($cfg['allowedMethods']) && is_array($cfg['allowedMethods'])
        ? array_values(array_unique(array_map('strtoupper', $cfg['allowedMethods'])))
        : [];
    $routeResources[$resource] = [
        'path' => isset($cfg['path']) ? $cfg['path'] : ('/api/:version/' . $resource),
        'allowedMethods' => $methods,
        'identifier' => array_key_exists('identifier', $cfg) ? $cfg['identifier'] : null,
    ];
}

file_put_contents(
    $routesSnapshotPath,
    json_encode([
        'description' => 'Snapshot of Gaia REST v1 route truth for api-tester generators. Regenerated from core/config/routes.php.',
        'source' => 'core/config/routes.php',
        'version' => 'v1',
        'resources' => $routeResources,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
);

/** Resources that are not standard JSON:API CRUD from metadata. */
$skipResources = [
    'forgetpassword' => 'Custom auth endpoint; no model metadata',
    'resetpassword' => 'Custom auth endpoint; requires reset token params',
    'integrationhook' => 'Anonymous webhook endpoint with a raw, signed body and the connection and hook secret in the query (Integrations D-007); client cases cover it',
    'introspect' => 'Service token introspection (token.introspect scope or X-Ares-Secret); client cases cover it',
    'upload' => 'File upload endpoint; not JSON:API collection CRUD',
    'userimage' => 'Multipart image upload endpoint',
    'milestoneoverview' => 'Custom endpoint; no model metadata',
    'issueplanning' => 'LLM/external dependency',
    'mention' => 'Backend SQL error on list (Mention.ified); blocked until fixed',
    'systemnotification' => 'GET-list only custom notifications feed',
    'badge' => 'No route identifier; nonstandard ACL resource',
    'scoreboard' => 'No route identifier; nonstandard ACL resource',
    'bulk' => 'Runs a batch of other REST calls; acl and client cases cover it',
    'projectai' => 'One row per project: the seeded rows and the project of a create are fixed; acl and client cases cover it',
    'docassist' => 'Only the acting agent updates a request and a create needs an AI-enabled project (Docs AI D-008); acl and client cases cover it',
    'docassistdecision' => 'Written by the collab server for a Docassist suggestion; the doc and project come from the request and one row per suggestion (Docs AI); acl and client cases cover it',
    'docaioptout' => 'The user is always the current user and one active row per doc and user (Docs AI); acl and client cases cover it',
    'runtimelane' => 'Service only: the observability service reads the lane view and users are denied (PP-007); acl and client cases cover it',
    'runtimeoverdue' => 'Service only: the observability service reads the overdue view and users are denied (Clock D-004); acl and client cases cover it',
    'clocktick' => 'Service only: Hermes posts its heartbeat, one row per subscriber, and users are denied (Schedules D-002); acl and client cases cover it',
    'runtimehealth' => 'Service only: a runtime reports its own machine health, one row per runtime, and users are denied; acl and client cases cover it (Runtime D-020)',
];

/** Resources where mutations are unsafe even if metadata exists (GET still enabled). */
$skipMutations = [
    'converser' => 'A converser joins a direct or group chat room once, as a project member, and a direct room\'s are fixed; client cases cover it',
    'chatroom' => 'A chat room is a direct thread (one per pair, no subject) or a group, and its type is fixed; client cases cover it',
    'agentcredential' => 'POST rotates the seeded agent profile\'s secret and PATCH is refused; client cases cover it',
    'agenttool' => 'A grant names a tool server or a tool, not both; client and acl cases cover it',
    'serviceclient' => 'Created by enrollment, not POST, and a PATCH may change only the status; acl cases cover it',
    'serviceenrollment' => 'POST and GET by id are the anonymous request and poll, and a PATCH may change only the status; client and acl cases cover it',
    'serviceenrollmenttoken' => 'POST returns the token once and refuses an unconfigured kind; client and acl cases cover it',
    'workflowrun' => 'A POST is a test run (test: true), not a create, and a PATCH only cancels a run (Runtime D-008); client cases cover it',
    'job' => 'Queued by Gaia, not POST, and a PATCH only replays a dead job or cancels a live one (Runtime D-008); client and acl cases cover it',
    'workflowedge' => 'An edge joins two nodes of its workflow on a free port; client cases cover it',
    'issuelink' => 'A link joins two issues of one workspace once and a PATCH may not change its type or issues; client and acl cases cover it',
    'doclink' => 'A link joins two existing docs once and a PATCH may not change its type or docs (Docs D-018); client and acl cases cover it',
    'agentstate' => 'Only the agent\'s own user writes it, one live row per subject, and a write names the stored version (Agent memory 1.1); client and acl cases cover it',
    'agentlesson' => 'Only the agent\'s own user proposes a lesson and people may only edit or retire it (Agent memory 1.2); client and acl cases cover it',
    'workflowdryrun' => 'A POST validates a sample and queues a job whose trace is stored (Workflows D-014); client and acl cases cover it',
    'capacitycalibration' => 'A POST queues a calibration job that benchmarks the workers and stores the result (Runtime D-016); client and acl cases cover it',
    'agentblock' => 'Only a runtime reports a block, for an agent it serves, and users only read (Agent runtime D-001); PHPUnit, client and acl cases cover it',
    'agentevent' => 'Only a runtime posts a hand-off, for an agent it serves, and users only read (Agent runtime D-001); PHPUnit, client and acl cases cover it',
    'capacityestimate' => 'A POST computes the estimate of an existing workflow or version in the create (Capacity D-002); client and acl cases cover it',
    'integrationconnection' => 'A POST needs a registered connector and its described fields, and a connection never changes workspace, connector key or version (Integrations D-002); PHPUnit, client and acl cases cover it',
    'integrationconnectiontest' => 'A POST needs an existing connection and queues a job whose result is stored (Integrations D-005); PHPUnit, client and acl cases cover it',
    'integrationoptionlist' => 'A POST needs an existing connection, an operation and a field that lists choices, and queues a job whose result is stored (Integrations D-026); PHPUnit, client and acl cases cover it',
    'integrationfieldlist' => 'A POST needs an existing connection whose connector lists custom fields and declares the event type, and queues a job whose result is stored (Integrations D-029); PHPUnit, client and acl cases cover it',
    'integrationwebhook' => 'A POST needs an existing connection and its hook URL with the current secret, so a generated body is refused (Integrations D-016); PHPUnit and acl cases cover it',
    'workflowversion' => 'A POST publishes a workflow whose draft runs and differs from its latest version, and a version is never changed (Workflows D-001); client and acl cases cover it',
];

/** Seeded fixture placeholders for get-by-id when available. */
$fixtureIds = [
    'activity' => '{activityId}',
    'agent' => '{agentId}',
    'agentcredential' => '{agentcredentialId}',
    'agentlesson' => '{agentlessonId}',
    'agentstate' => '{agentstateId}',
    'chatroom' => '{chatroomId}',
    'converser' => '{converserId}',
    'doclink' => '{doclinkId}',
    'issuelink' => '{issuelinkId}',
    'serviceclient' => '{serviceclientId}',
    'job' => '{jobId}',
    'jobattempt' => '{jobattemptId}',
    'integrationdelivery' => '{integrationdeliveryId}',
    'integrationlink' => '{integrationlinkId}',
    'agenttool' => '{agenttoolId}',
    'agentskill' => '{agentskillId}',
    'conversationroom' => '{conversationroomId}',
    // A count row's id is its room's id.
    'conversationroomcount' => '{conversationroomId}',
    'doc' => '{docId}',
    'doccontent' => '{doccontentId}',
    'docassist' => '{docassistId}',
    'docassistdecision' => '{docassistdecisionId}',
    // A totals row's id is derived from its project, doc, day and run kind (seeded totals doc).
    'docassisttotal' => '{docassisttotalId}',
    'docaioptout' => '{docaioptoutId}',
    'docversion' => '{docversionId}',
    'docversionstate' => '{docversionstateId}',
    'idea' => '{ideaId}',
    'ideamessage' => '{ideamessageId}',
    'ideaplan' => '{ideaplanId}',
    'ideaplanissue' => '{ideaplanissueId}',
    'issue' => '{issueId}',
    'issuestatus' => '{issuestatusId}',
    'issuetype' => '{issuetypeId}',
    'membership' => '{membershipId}',
    'milestone' => '{milestoneId}',
    'project' => '{projectId}',
    'projectai' => '{projectaiId}',
    'role' => '{roleId}',
    'savedsearch' => '{savedSearchId}',
    'skill' => '{skillId}',
    'systemnotificationrecipient' => '{systemnotificationrecipientId}',
    'timelog' => '{timelogId}',
    'tool' => '{toolId}',
    'toolserver' => '{toolserverId}',
    'user' => '{userId}',
    'useridentity' => '{useridentityId}',
    'workflow' => '{workflowId}',
    'workflowactorstep' => '{workflowactorstepId}',
    'workflowedge' => '{workflowedgeId}',
    'workflownode' => '{workflownodeId}',
    'workflowreference' => '{workflowreferenceId}',
    'workflowrun' => '{workflowrunId}',
    'workflowrunstep' => '{workflowrunstepId}',
    'runtoken' => '{runtokenId}',
    'runattention' => '{failedRunattentionId}',
    'repository' => '{repositoryId}',
    'workspace' => '{workspaceId}',
    // A member row's id is derived from its workspace and user (seeded member workspace).
    'workspacemember' => '{workspacememberId}',
    // A milestone row's id is derived from its workspace and milestone name (seeded milestone workspace).
    'workspacemilestone' => '{workspacemilestoneId}',
];

/** relatedTo/relatedId defaults inferred from metadata relationships / known modules. */
$relatedDefaults = [
    'activity' => ['relatedTo' => 'issue', 'relatedId' => '{issueId}'],
    'comment' => ['relatedTo' => 'conversationrooms', 'relatedId' => '{conversationroomId}'],
    'vote' => ['relatedTo' => 'conversationrooms', 'relatedId' => '{conversationroomId}'],
    'membership' => ['projectId' => '{projectId}', 'userId' => '{memberUserId}'],
    // A seeded tag of the doc's project that the doc doesn't have yet (Tags D-001).
    // An unused seeded state of the doc the generated POST uses (Docs D-006).
    'docversion' => ['kind' => 'auto', 'stateId' => '{docversionSpareStateId}', 'schemaVersion' => 1],
    'tagged' => ['relatedTo' => 'doc', 'relatedId' => '{docId}', 'tagId' => '{tagId}'],
];

/** Extra required/useful attributes beyond null=>false inference. */
$extraAttributes = [
    'project' => ['name' => 'API Tester Runtime Project', 'status' => 'new', 'type' => 'software', 'projectManager' => '{userId}', 'done' => 0],
    'workflow' => ['workspaceId' => '{workspaceId}'],
    'workspace' => ['shortCode' => 'apiws{runId}'],
    'issue' => [
        'subject' => 'API Tester Runtime Issue',
        'owner' => '{userId}',
        'ownerId' => '{userId}',
        'assignee' => '{userId}',
        'reportedUser' => '{userId}',
        'typeId' => '{issuetypeId}',
        'statusId' => '{issuestatusId}',
        'priority' => 'medium',
        'projectId' => '{projectId}',
        'projectShortcode' => '{projectShortcode}',
        'isPlanned' => 0,
        'isReopened' => 0,
    ],
    'user' => [
        'name' => 'API Tester Created',
        'email' => 'api-tester-created@example.com',
        'password' => 'unit-testing',
        'accountStatus' => 'active',
        'type' => 'human',
    ],
    'toolserver' => [
        'workspaceId' => '{workspaceId}',
    ],
    'skill' => [
        'workspaceId' => '{workspaceId}',
    ],
    'agent' => [
        'name' => 'API Tester Agent',
        'email' => 'api-tester-agent-{runId}@example.com',
        'purpose' => 'Created by the api-tester backend suite',
        'workspaceId' => '{workspaceId}',
        'sponsorId' => '{userId}',
        'rolePrompt' => 'You are a test agent.',
        'modelConfig' => '{"simple":"sonnet","complex":"opus","escalation":"opus"}',
        'maxTurns' => 40,
        'maxRunsPerIssue' => 10,
        'permissionMode' => 'acceptEdits',
    ],
    'role' => [
        'name' => 'API Tester Role',
        'description' => 'Role created by api-tester backend suite',
    ],
    'chatroom' => [
        'subject' => 'API Tester Chatroom',
        'roomType' => 'group',
        'projectId' => '{projectId}',
    ],
    'userqualification' => [
        'userId' => '{userId}',
        'type' => 'degree',
        'title' => 'API Tester Degree',
    ],
    'tag' => ['tag' => 'api-tester-tag-{runId}', 'projectId' => '{projectId}'],
    'issuestatus' => [
        'name' => 'api_tester_status',
        'translations' => ['en-us' => 'API Tester Status'],
    ],
    'issuetype' => [
        'name' => 'api_tester_type',
        'translations' => ['en-us' => 'API Tester Type'],
    ],
    'wiki' => ['name' => 'API Tester Wiki', 'projectId' => '{projectId}'],
    'savedsearch' => [
        'name' => 'API Tester Saved Search',
        'relatedTo' => 'issue',
        'searchquery' => '(Issue.projectId : {projectId})',
        'projectId' => '{projectId}',
        'public' => 1,
    ],
    'permission' => [
        'resourceName' => 'wiki.get',
        'allowed' => '1',
        'roleId' => '{roleId}',
    ],
];

/** Fields an update may not change, so PATCH cases pick another field. */
$immutableFields = [
    'issuestatus' => ['name'],
    'issuetype' => ['name'],
];

/** Custom non-JSON:API request bodies. */
$customBodies = [
    'systemnotificationrecipient' => [
        'markAllAsRead' => true,
        'userId' => '{userId}',
    ],
    'permission' => [
        'data' => [
            'type' => 'permission',
            'attributes' => [
                'resourceName' => 'wiki.get',
                'allowed' => '1',
                'roleId' => '{roleId}',
            ],
        ],
    ],
];

/**
 * Load model metadata array for a REST resource name.
 *
 * @param string $resource
 * @param string $metadataDir
 * @return array|null
 */
function loadMetadata($resource, $metadataDir)
{
    $modelName = ucfirst($resource);
    $path = $metadataDir . '/' . $modelName . '.php';
    if (!is_file($path)) {
        return null;
    }
    $models = [];
    include $path;
    if (isset($models[$modelName]) && is_array($models[$modelName])) {
        return $models[$modelName];
    }
    // Some files only set $models['X'] and return $models
    return null;
}

/**
 * Fields set automatically by behaviors / system.
 *
 * @param array $fieldMeta
 * @param string $name
 * @return bool
 */
function isSystemField($name, array $fieldMeta)
{
    static $system = [
        'id' => true,
        'dateCreated' => true,
        'dateModified' => true,
        'createdUser' => true,
        'createdUserName' => true,
        'modifiedUser' => true,
        'modifiedUserName' => true,
        'deleted' => true,
    ];
    if (isset($system[$name])) {
        return true;
    }
    if (!empty($fieldMeta['identifier'])) {
        return true;
    }
    // Skip audit display names (createdUserName → createdUser), but keep name→id.
    if (!empty($fieldMeta['linkedTo'])) {
        $linked = $fieldMeta['linkedTo'];
        if ($linked === 'createdUser' || $linked === 'modifiedUser' || $linked === 'relatedUser') {
            return true;
        }
        if ($linked !== 'id' && (substr($name, -4) === 'Name' || substr($name, -4) === 'name')) {
            return true;
        }
    }
    return false;
}

/**
 * @param string $resource
 * @param array  $meta
 * @param array  $relatedDefaults
 * @param array  $extraAttributes
 * @return array attributes map
 */
function buildAttributes($resource, array $meta, array $relatedDefaults, array $extraAttributes)
{
    $attrs = [];
    $fields = isset($meta['fields']) && is_array($meta['fields']) ? $meta['fields'] : [];

    foreach ($fields as $name => $fieldMeta) {
        if (!is_array($fieldMeta)) {
            continue;
        }
        if (isSystemField($name, $fieldMeta)) {
            continue;
        }
        $required = (isset($fieldMeta['null']) && $fieldMeta['null'] === false && !array_key_exists('default', $fieldMeta));
        if (!$required) {
            continue;
        }
        $attrs[$name] = sampleValue($resource, $name, $fieldMeta, $relatedDefaults);
    }

    if (isset($relatedDefaults[$resource]) && is_array($relatedDefaults[$resource])) {
        foreach ($relatedDefaults[$resource] as $k => $v) {
            $attrs[$k] = $v;
        }
    }

    if (isset($extraAttributes[$resource]) && is_array($extraAttributes[$resource])) {
        foreach ($extraAttributes[$resource] as $k => $v) {
            $attrs[$k] = $v;
        }
    }

    // Common FK convenience when metadata requires projectId.
    if (isset($fields['projectId']) && !isset($attrs['projectId'])) {
        $nullOk = !isset($fields['projectId']['null']) || $fields['projectId']['null'] === true;
        if (!$nullOk || in_array($resource, ['milestone', 'issuetype', 'issuestatus', 'timelog', 'conversationroom', 'wiki', 'savedsearch'], true)) {
            $attrs['projectId'] = '{projectId}';
        }
    }
    if (isset($fields['projectShortcode']) && isset($attrs['projectId']) && !isset($attrs['projectShortcode'])) {
        $attrs['projectShortcode'] = '{projectShortcode}';
    }

    return $attrs;
}

/**
 * @param string $resource
 * @param string $name
 * @param array  $fieldMeta
 * @param array  $relatedDefaults
 * @return mixed
 */
function sampleValue($resource, $name, array $fieldMeta, array $relatedDefaults)
{
    static $fk = [
        'projectId' => '{projectId}',
        'projectShortcode' => '{projectShortcode}',
        'userId' => '{userId}',
        'issueId' => '{issueId}',
        'ideaId' => '{ideaId}',
        'docId' => '{docId}',
        'ideaplanId' => '{ideaplanId}',
        'milestoneId' => '{milestoneId}',
        'roleId' => '{roleId}',
        'typeId' => '{issuetypeId}',
        'statusId' => '{issuestatusId}',
        'owner' => '{userId}',
        'assignee' => '{userId}',
        'reportedUser' => '{userId}',
        'projectManager' => '{userId}',
        'systemNotificationId' => '{systemnotificationId}',
        'agentId' => '{agentId}',
        'agentcredentialId' => '{agentcredentialId}',
        'serviceclientId' => '{serviceclientId}',
        'toolserverId' => '{toolserverId}',
        'toolServerId' => '{toolserverId}',
        'toolId' => '{toolId}',
        'agenttoolId' => '{agenttoolId}',
        'useridentityId' => '{useridentityId}',
        'skillId' => '{skillId}',
        'agentskillId' => '{agentskillId}',
        'workflowId' => '{workflowId}',
        'workflowactorstepId' => '{workflowactorstepId}',
        'workflownodeId' => '{workflownodeId}',
        'workflowedgeId' => '{workflowedgeId}',
        'workflowreferenceId' => '{workflowreferenceId}',
        'repositoryId' => '{repositoryId}',
        'workspaceId' => '{workspaceId}',
        'issuelinkId' => '{issuelinkId}',
        'chatRoomId' => '{chatroomId}',
        'doclinkId' => '{doclinkId}',
        'agentstateId' => '{agentstateId}',
        'agentlessonId' => '{agentlessonId}',
    ];
    if (isset($fk[$name])) {
        return $fk[$name];
    }
    if ($name === 'relatedId' && isset($relatedDefaults[$resource]['relatedId'])) {
        return $relatedDefaults[$resource]['relatedId'];
    }
    if ($name === 'relatedTo' && isset($relatedDefaults[$resource]['relatedTo'])) {
        return $relatedDefaults[$resource]['relatedTo'];
    }

    $length = isset($fieldMeta['length']) ? (int) $fieldMeta['length'] : 0;
    $type = isset($fieldMeta['type']) ? $fieldMeta['type'] : 'varchar';
    switch ($type) {
        case 'bool':
        case 'boolean':
            return 0;
        case 'int':
        case 'integer':
            return 1;
        case 'float':
        case 'double':
            return 1.0;
        case 'date':
            return 'CURRENT_DATE';
        case 'datetime':
            return 'CURRENT_DATETIME';
        case 'text':
            return 'API Tester ' . $resource . ' ' . $name;
        default:
            if (stripos($name, 'email') !== false) {
                return fitLength('api-tester-' . $resource . '@example.com', $length);
            }
            if (stripos($name, 'password') !== false) {
                return 'unit-testing';
            }
            if ($name === 'status') {
                return fitLength('new', $length);
            }
            if ($name === 'priority') {
                return 'medium';
            }
            if ($name === 'type' && $resource === 'activity') {
                return 'create';
            }
            if ($name === 'type' && $resource === 'project') {
                return 'software';
            }
            if ($name === 'type' && $resource === 'chatroom') {
                return 'group';
            }
            if ($name === 'type' && $resource === 'userqualification') {
                return 'degree';
            }
            if ($name === 'roomType') {
                return 'discussion';
            }
            if ($name === 'milestoneType') {
                return 'sprint';
            }
            if ($name === 'accountStatus') {
                return 'active';
            }
            if ($name === 'context' && $resource === 'timelog') {
                return 'spent';
            }
            if ($name === 'url' && $resource === 'repository') {
                return 'https://github.com/projects4me/api-repository.git';
            }
            if ($name === 'category' && $resource === 'workflownode') {
                return 'action';
            }
            if ($name === 'kind' && $resource === 'workflownode') {
                return 'end';
            }
            return fitLength('api-' . $resource . '-' . $name, $length > 0 ? $length : 40);
    }
}

/**
 * @param string $value
 * @param int    $length
 * @return string
 */
function fitLength($value, $length)
{
    if ($length <= 0) {
        return $value;
    }
    if (strlen($value) <= $length) {
        return $value;
    }
    return substr($value, 0, $length);
}

/**
 * Pick a field to mutate in PATCH (avoid short enum/FK columns).
 *
 * @param array $attrs
 * @param array $meta
 * @return array|null [field, value]
 */
function patchChange(array $attrs, array $meta = [])
{
    static $avoid = [
        'ideaId' => true,
        'ideaplanId' => true,
        'issueId' => true,
        'version' => true,
        'kind' => true,
        'key' => true,
        'relatedTo' => true,
        'relatedId' => true,
        'type' => true,
        'status' => true,
        'context' => true,
        'roomType' => true,
        'priority' => true,
        'accountStatus' => true,
        'milestoneType' => true,
        'searchquery' => true,
        'password' => true,
        'email' => true,
        'projectId' => true,
        'projectShortcode' => true,
        'userId' => true,
        'roleId' => true,
        'typeId' => true,
        'statusId' => true,
        'owner' => true,
        'assignee' => true,
        'reportedUser' => true,
        'projectManager' => true,
        'isPlanned' => true,
        'isReopened' => true,
        'done' => true,
        'public' => true,
        'agentId' => true,
        'agentcredentialId' => true,
        'serviceclientId' => true,
        'toolserverId' => true,
        'toolServerId' => true,
        'toolId' => true,
        'agenttoolId' => true,
        'useridentityId' => true,
        'skillId' => true,
        'agentskillId' => true,
        'workflowId' => true,
        'workflowactorstepId' => true,
        'workflownodeId' => true,
        'workflowedgeId' => true,
        'workflowreferenceId' => true,
        'repositoryId' => true,
        'workspaceId' => true,
        'issuelinkId' => true,
        'chatRoomId' => true,
        'doclinkId' => true,
        'agentstateId' => true,
        'agentlessonId' => true,
    ];
    $fields = isset($meta['fields']) && is_array($meta['fields']) ? $meta['fields'] : [];
    $prefer = ['name', 'subject', 'description', 'title', 'tag', 'comment', 'institution'];
    foreach ($prefer as $field) {
        if (!isset($fields[$field]) || isset($avoid[$field])) {
            continue;
        }
        // Allow {runId} so unique-constrained fields stay unique across soft-deleted leftovers.
        $attr = (isset($attrs[$field]) && is_string($attrs[$field])) ? $attrs[$field] : null;
        $base = ($attr !== null && (strpos($attr, '{') === false || strpos($attr, '{runId}') !== false))
            ? $attr
            : 'API Tester';
        $newVal = $base . ' Updated';
        $len = isset($fields[$field]['length']) ? (int) $fields[$field]['length'] : 0;
        $fieldType = isset($fields[$field]['type']) ? $fields[$field]['type'] : 'varchar';
        if ($fieldType === 'text') {
            $len = 0;
        }
        if ($len > 0) {
            $newVal = fitLength($newVal, $len);
            if ($newVal === $base) {
                $newVal = fitLength('U-' . $base, $len);
            }
            if ($newVal === $base) {
                continue;
            }
        }
        return [$field, $newVal];
    }
    foreach ($attrs as $field => $value) {
        if (isset($avoid[$field]) || !is_string($value) || strpos($value, '{') !== false) {
            continue;
        }
        $len = isset($fields[$field]['length']) ? (int) $fields[$field]['length'] : 0;
        if ($len > 0 && $len < 12) {
            continue;
        }
        $newVal = $value . ' Updated';
        if ($len > 0) {
            $newVal = fitLength($newVal, $len);
            if ($newVal === $value) {
                continue;
            }
        }
        return [$field, $newVal];
    }
    return null;
}

$apis = [];
$stats = [
    'resources' => 0,
    'withMetadata' => 0,
    'skippedResources' => 0,
    'enabled' => 0,
    'disabled' => 0,
];

foreach ($routeResources as $resource => $routeCfg) {
    $stats['resources']++;
    $methods = $routeCfg['allowedMethods'];
    $hasId = !empty($routeCfg['identifier']);
    $base = '/api/v1/' . $resource;

    if (isset($skipResources[$resource])) {
        $stats['skippedResources']++;
        // Still emit disabled list GET for visibility when GET allowed.
        if (in_array('GET', $methods, true)) {
            $apis[] = [
                'id' => "get-{$resource}-api-v1-{$resource}",
                'method' => 'GET',
                'path' => $base,
                'resource' => $resource,
                'auth' => true,
                'expects' => ['status' => 200, 'shape' => 'json'],
                'enabled' => false,
                'skipReason' => $skipResources[$resource],
                'source' => 'backend-metadata',
            ];
            $stats['disabled']++;
        }
        continue;
    }

    // Token is special.
    if ($resource === 'token') {
        if (in_array('POST', $methods, true)) {
            $apis[] = [
                'id' => 'post-token-api-v1-token',
                'method' => 'POST',
                'path' => '/api/v1/token',
                'resource' => 'token',
                'auth' => false,
                'expects' => ['status' => 200, 'shape' => 'oauth.token'],
                'source' => 'backend-metadata',
            ];
            $stats['enabled']++;
        }
        continue;
    }

    // System settings exposes ACL moduleActions catalog (not model CRUD).
    if ($resource === 'systemsetting') {
        if (in_array('GET', $methods, true)) {
            $apis[] = [
                'id' => 'get-systemsetting-api-v1-systemsetting',
                'method' => 'GET',
                'path' => '/api/v1/systemsetting',
                'resource' => 'systemsetting',
                'auth' => true,
                'expects' => ['status' => 200, 'shape' => 'json'],
                'source' => 'backend-metadata',
            ];
            $stats['enabled']++;
        }
        continue;
    }

    $meta = loadMetadata($resource, $metadataDir);
    if ($meta === null) {
        $stats['skippedResources']++;
        if (in_array('GET', $methods, true)) {
            $apis[] = [
                'id' => "get-{$resource}-api-v1-{$resource}",
                'method' => 'GET',
                'path' => $base,
                'resource' => $resource,
                'auth' => true,
                'expects' => ['status' => 200, 'shape' => 'json'],
                'query' => ['limit' => 5, 'page' => 1],
                'enabled' => false,
                'skipReason' => 'No app/metadata/model for resource',
                'source' => 'backend-metadata',
            ];
            $stats['disabled']++;
        }
        continue;
    }
    $stats['withMetadata']++;

    $attrs = buildAttributes($resource, $meta, $relatedDefaults, $extraAttributes);
    $runtimeKey = 'runtime.' . $resource . 'Id';

    // GET list
    if (in_array('GET', $methods, true)) {
        $apis[] = [
            'id' => "get-{$resource}-api-v1-{$resource}",
            'method' => 'GET',
            'path' => $base,
            'resource' => $resource,
            'auth' => true,
            'expects' => ['status' => 200, 'shape' => 'jsonapi.collection'],
            'query' => ['limit' => 5, 'page' => 1],
            'source' => 'backend-metadata',
        ];
        $stats['enabled']++;

        if ($hasId && isset($fixtureIds[$resource])) {
            $apis[] = [
                'id' => "get-{$resource}-api-v1-{$resource}-id",
                'method' => 'GET',
                'path' => $base . '/' . $fixtureIds[$resource],
                'resource' => $resource,
                'auth' => true,
                'expects' => [
                    'status' => 200,
                    'shape' => 'jsonapi.resource',
                    'idsIncludes' => [$fixtureIds[$resource]],
                ],
                'source' => 'backend-metadata',
            ];
            $stats['enabled']++;
        }
    }

    $canMutate = (!empty($attrs) || isset($customBodies[$resource])) && !isset($skipMutations[$resource]);
    $jsonApiBody = isset($customBodies[$resource])
        ? $customBodies[$resource]
        : [
            'data' => [
                'type' => $resource,
                'attributes' => empty($attrs) ? new stdClass() : $attrs,
            ],
        ];

    // POST create + runtime lifecycle
    if (in_array('POST', $methods, true)) {
        if (isset($skipMutations[$resource])) {
            $apis[] = [
                'id' => "post-{$resource}-api-v1-{$resource}",
                'method' => 'POST',
                'path' => $base,
                'resource' => $resource,
                'auth' => true,
                'body' => $jsonApiBody,
                'expects' => ['status' => 201, 'shape' => 'jsonapi.resource'],
                'enabled' => false,
                'skipReason' => $skipMutations[$resource],
                'source' => 'backend-metadata',
            ];
            $stats['disabled']++;
        } elseif (!$canMutate || (isset($attrs) && empty($attrs) && !isset($customBodies[$resource]))) {
            $apis[] = [
                'id' => "post-{$resource}-api-v1-{$resource}",
                'method' => 'POST',
                'path' => $base,
                'resource' => $resource,
                'auth' => true,
                'body' => $jsonApiBody,
                'expects' => ['status' => 201, 'shape' => 'jsonapi.resource'],
                'enabled' => false,
                'skipReason' => 'Metadata did not yield writable required attributes',
                'source' => 'backend-metadata',
            ];
            $stats['disabled']++;
        } else {
            $post = [
                'id' => "post-{$resource}-api-v1-{$resource}",
                'method' => 'POST',
                'path' => $base,
                'resource' => $resource,
                'auth' => true,
                'body' => $jsonApiBody,
                'source' => 'backend-metadata',
            ];
            if ($resource === 'systemnotificationrecipient') {
                $post['expects'] = ['status' => 200, 'shape' => 'json'];
            } elseif (isset($customBodies[$resource])) {
                // Custom JSON:API body (e.g. permission) still returns a created resource.
                $post['expects'] = ['status' => 201, 'shape' => 'jsonapi.resource'];
            } else {
                $post['store'] = [$runtimeKey => 'data.id'];
                $post['expects'] = ['status' => 201, 'shape' => 'jsonapi.resource'];
            }
            $apis[] = $post;
            $stats['enabled']++;

            // Runtime GET / PATCH / DELETE only for JSON:API creates with store.
            // PUT is omitted: RestController::putAction is not implemented.
            if (!isset($customBodies[$resource]) && $hasId) {
                if (in_array('GET', $methods, true)) {
                    $apis[] = [
                        'id' => "get-{$resource}-api-v1-{$resource}-runtime-id",
                        'method' => 'GET',
                        'path' => $base . '/{' . $runtimeKey . '}',
                        'resource' => $resource,
                        'auth' => true,
                        'expects' => [
                            'status' => 200,
                            'shape' => 'jsonapi.resource',
                            'idsIncludes' => ['{' . $runtimeKey . '}'],
                        ],
                        'source' => 'backend-metadata',
                    ];
                    $stats['enabled']++;
                }

                $immutable = isset($immutableFields[$resource]) ? array_flip($immutableFields[$resource]) : [];
                $patchMeta = $meta;
                if (isset($patchMeta['fields']) && is_array($patchMeta['fields'])) {
                    $patchMeta['fields'] = array_diff_key($patchMeta['fields'], $immutable);
                }
                $change = patchChange(array_diff_key($attrs, $immutable), $patchMeta);
                if (in_array('PATCH', $methods, true) && $change) {
                    list($field, $newVal) = $change;
                    $apis[] = [
                        'id' => "patch-{$resource}-api-v1-{$resource}-id",
                        'method' => 'PATCH',
                        'path' => $base . '/{' . $runtimeKey . '}',
                        'resource' => $resource,
                        'auth' => true,
                        'body' => [
                            'data' => [
                                'type' => $resource,
                                'id' => '{' . $runtimeKey . '}',
                                'attributes' => [$field => $newVal],
                            ],
                        ],
                        'expects' => [
                            'status' => 200,
                            'shape' => 'jsonapi.resource',
                            'attributesEqual' => [$field => $newVal],
                        ],
                        'source' => 'backend-metadata',
                    ];
                    $stats['enabled']++;
                }

                if (in_array('DELETE', $methods, true)) {
                    $del = [
                        'id' => "delete-{$resource}-api-v1-{$resource}-runtime-id",
                        'method' => 'DELETE',
                        'path' => $base . '/{' . $runtimeKey . '}',
                        'resource' => $resource,
                        'auth' => true,
                        'expects' => ['status' => [200, 204], 'shape' => 'json'],
                        'source' => 'backend-metadata',
                    ];
                    if ($resource === 'membership') {
                        $del['query'] = ['newAssigneeId' => '{userId}'];
                    }
                    $apis[] = $del;
                    $stats['enabled']++;
                }
            }
        }
    } else {
        // No POST: still emit disabled stubs for PATCH/DELETE when route allows them.
        foreach (['PATCH', 'DELETE'] as $m) {
            if (!in_array($m, $methods, true) || !$hasId) {
                continue;
            }
            $verb = strtolower($m);
            $apis[] = [
                'id' => "{$verb}-{$resource}-api-v1-{$resource}-id",
                'method' => $m,
                'path' => $base . '/{' . $resource . 'Id}',
                'resource' => $resource,
                'auth' => true,
                'expects' => ['status' => 200, 'shape' => 'json'],
                'enabled' => false,
                'skipReason' => 'No POST lifecycle to create disposable runtime id',
                'source' => 'backend-metadata',
            ];
            $stats['disabled']++;
        }
    }
}

// Backend smoke checks known from RestController (not frontend).
$apis[] = [
    'id' => 'get-user-api-v1-user-me',
    'method' => 'GET',
    'path' => '/api/v1/user/me',
    'resource' => 'user',
    'auth' => true,
    'expects' => [
        'status' => 200,
        'shape' => 'jsonapi.resource',
        'attributesPresent' => ['email'],
    ],
    'source' => 'backend-metadata',
];
$apis[] = [
    'id' => 'get-user-api-v1-user-unauthorized',
    'method' => 'GET',
    'path' => '/api/v1/user',
    'resource' => 'user',
    'auth' => false,
    'query' => ['limit' => 1, 'page' => 1],
    'expects' => [
        'status' => [401, 403],
        'shape' => 'error',
    ],
    'source' => 'backend-metadata',
];
$stats['enabled'] += 2;

$out = [
    'name' => 'gaia-backend-apis',
    'version' => 3,
    'basePath' => '/api/v1',
    'generatedFrom' => [
        'routes' => 'tools/api-tester/sources/server-routes/routes.v1.json',
        'routesSource' => 'core/config/routes.php',
        'metadata' => 'app/metadata/model',
    ],
    'summary' => [
        'total' => count($apis),
        'enabled' => $stats['enabled'],
        'disabled' => $stats['disabled'],
        'routeResources' => $stats['resources'],
        'withMetadata' => $stats['withMetadata'],
        'skippedResources' => $stats['skippedResources'],
    ],
    'apis' => $apis,
];

file_put_contents($backendPath, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Synced {$routesSnapshotPath}\n";
echo "Wrote " . count($apis) . " APIs to {$backendPath}\n";
echo "  enabled: {$stats['enabled']}, disabled: {$stats['disabled']}\n";
echo "  metadata resources: {$stats['withMetadata']}, skipped resources: {$stats['skippedResources']}\n";
