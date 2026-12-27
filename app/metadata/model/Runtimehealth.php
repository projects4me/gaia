<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The latest machine health report of each runtime (Runtime D-020). A runtime posts `{dockerHealthy, load1, cpuCount,
 * memAvailablePercent, runningSuites, gaiaReachable}` about once a minute; Gaia keeps one row per runtime (a Serviceclient),
 * which each report replaces (Runtimehealth::save() upserts on the unique runtimeId). `reportedAt` is the database clock
 * when the report arrived. RuntimeHealthJudge answers from the row whether the machine is calm or healthy. A runtime
 * creates and reads its own row, the observability service reads all rows (Rbac D-076), system admins read; rows are not
 * deleted and users cannot create (a create without a calling service client is refused).
 */
$models['Runtimehealth'] = array(
    'tableName' => 'runtime_health',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUNTIMEHEALTH_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'runtimeId' => array(
            'name' => 'runtimeId',
            'label' => 'LBL_RUNTIMEHEALTH_RUNTIME_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'system' => true,
            'relatedIdentifier' => true,
        ),
        'serviceClientId' => array(
            'name' => 'serviceClientId',
            'label' => 'LBL_RUNTIMEHEALTH_SERVICE_CLIENT_ID',
            'type' => 'varchar',
            'length' => '80',
            'null' => false,
            'system' => true,
        ),
        'dockerHealthy' => array(
            'name' => 'dockerHealthy',
            'label' => 'LBL_RUNTIMEHEALTH_DOCKER_HEALTHY',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
        ),
        'load1' => array(
            'name' => 'load1',
            'label' => 'LBL_RUNTIMEHEALTH_LOAD1',
            'type' => 'float',
            'null' => false,
        ),
        'cpuCount' => array(
            'name' => 'cpuCount',
            'label' => 'LBL_RUNTIMEHEALTH_CPU_COUNT',
            'type' => 'int',
            'null' => false,
        ),
        'memAvailablePercent' => array(
            'name' => 'memAvailablePercent',
            'label' => 'LBL_RUNTIMEHEALTH_MEM_AVAILABLE_PERCENT',
            'type' => 'float',
            'null' => false,
        ),
        'runningSuites' => array(
            'name' => 'runningSuites',
            'label' => 'LBL_RUNTIMEHEALTH_RUNNING_SUITES',
            'type' => 'text',
            'null' => true,
        ),
        'gaiaReachable' => array(
            'name' => 'gaiaReachable',
            'label' => 'LBL_RUNTIMEHEALTH_GAIA_REACHABLE',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
        ),
        'reportedAt' => array(
            'name' => 'reportedAt',
            'label' => 'LBL_RUNTIMEHEALTH_REPORTED_AT',
            'type' => 'datetime',
            'null' => false,
            'system' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_RUNTIMEHEALTH_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'runtimeId' => array(
            'type' => 'unique',
            'columns' => array('runtimeId'),
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(
        'runtimehealthBehavior',
    ),
    'acl' => [
        'service' => [
            [
                'actions' => ['create', 'get'],
                'kinds' => ['runtime'],
                'filter' => 'Runtimehealth.serviceClientId = :serviceClientId:',
                'fields' => ['dockerHealthy', 'load1', 'cpuCount', 'memAvailablePercent', 'runningSuites', 'gaiaReachable'],
            ],
            [
                'actions' => ['get'],
                'kinds' => ['observability'],
            ],
        ],
    ],
);

return $models;
