<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One capacity calibration of this installation (PP-018, Runtime D-016): a benchmark of what the runtime can sustain.
 * Created by `POST` (capacitycalibrationBehavior takes nothing from the body and stores it `queued`;
 * CapacityCalibrationQueueComponent queues its `capacity.calibrate` job in the save's transaction) or, on a new
 * installation, by the workers' InstallCalibration startup task (no creating user then). Read with `GET`, never changed
 * or deleted by a request. It is in no project, so only the capacitycalibration.* permissions, granted by hand to
 * system administrators, open it.
 *
 * Status: queued, running, done, skipped (core pressure), failed (the job ran out of attempts). The `result` JSON of a
 * done calibration is CalibrationResult's: `{lanes: {<lane>: {workers, workerSecondsPerHour, jobOverheadMs: {p50,
 * p95}|null, probes: {run, cancelled}}}, dbWritesPerHour, dbConnections: {max, inUse}|null, measuredAt}`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Capacitycalibration'] = array(
    'tableName' => 'capacity_calibrations',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_STATUS',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
            'default' => 'queued',
        ),
        'result' => array(
            'name' => 'result',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_RESULT',
            'type' => 'text',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => true,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_CAPACITY_CALIBRATIONS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // The install task's question (is one done, queued or running?) and the latest calibration of a status.
        'status_dateCreated' => array(
            'type' => 'index',
            'columns' => array('status', 'dateCreated'),
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'softDeleteBehavior',
        'capacitycalibrationBehavior',
    ),
    'acl' => [],
);

return $models;
