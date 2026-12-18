<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The rolling cost of one subject (Runtime D-018, PP-018): a workflow node kind (subjectType `node`, subjectKey the
 * kind, e.g. update_record) or a connector operation (subjectType `operation`, subjectKey `<connector>:<operation>`),
 * as the p50 and p95 of each measure over the last windowDays days. A node's measures come from finished workflow run
 * steps; an operation's only from the delivery duration, so its other measures are null. Replaced nightly by
 * Gaia\Libraries\Capacity\CostProfiler. Internal: no controller, no route, no ACL.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Costprofile'] = array(
    'tableName' => 'cost_profiles',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_COSTPROFILE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'subjectType' => array(
            'name' => 'subjectType',
            'label' => 'LBL_COSTPROFILE_SUBJECT_TYPE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'subjectKey' => array(
            'name' => 'subjectKey',
            'label' => 'LBL_COSTPROFILE_SUBJECT_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'p50DurationMs' => array(
            'name' => 'p50DurationMs',
            'label' => 'LBL_COSTPROFILE_P50_DURATION_MS',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p95DurationMs' => array(
            'name' => 'p95DurationMs',
            'label' => 'LBL_COSTPROFILE_P95_DURATION_MS',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p50DbWrites' => array(
            'name' => 'p50DbWrites',
            'label' => 'LBL_COSTPROFILE_P50_DB_WRITES',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p95DbWrites' => array(
            'name' => 'p95DbWrites',
            'label' => 'LBL_COSTPROFILE_P95_DB_WRITES',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p50ExternalMs' => array(
            'name' => 'p50ExternalMs',
            'label' => 'LBL_COSTPROFILE_P50_EXTERNAL_MS',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p95ExternalMs' => array(
            'name' => 'p95ExternalMs',
            'label' => 'LBL_COSTPROFILE_P95_EXTERNAL_MS',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p50PayloadBytes' => array(
            'name' => 'p50PayloadBytes',
            'label' => 'LBL_COSTPROFILE_P50_PAYLOAD_BYTES',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'p95PayloadBytes' => array(
            'name' => 'p95PayloadBytes',
            'label' => 'LBL_COSTPROFILE_P95_PAYLOAD_BYTES',
            'type' => 'float',
            'length' => '11',
            'null' => true,
        ),
        'sampleCount' => array(
            'name' => 'sampleCount',
            'label' => 'LBL_COSTPROFILE_SAMPLE_COUNT',
            'type' => 'int',
            'null' => false,
        ),
        'windowDays' => array(
            'name' => 'windowDays',
            'label' => 'LBL_COSTPROFILE_WINDOW_DAYS',
            'type' => 'int',
            'null' => false,
        ),
        'computedAt' => array(
            'name' => 'computedAt',
            'label' => 'LBL_COSTPROFILE_COMPUTED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'subjectType_subjectKey' => array(
            'type' => 'unique',
            'columns' => array('subjectType', 'subjectKey'),
        ),
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
