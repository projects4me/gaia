<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One attempt at running a job (Runtime D-001): which attempt it was, how it ended (outcome, error class and error)
 * and how long it took. Written by Gaia\Libraries\Runtime\JobQueue in the transaction that ends the attempt; read
 * through the API by system administrators, like Job (Runtime D-008). Times are UTC.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Jobattempt'] = array(
    'tableName' => 'job_attempts',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_JOBATTEMPT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'jobId' => array(
            'name' => 'jobId',
            'label' => 'LBL_JOBATTEMPT_JOB_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'attempt' => array(
            'name' => 'attempt',
            'label' => 'LBL_JOBATTEMPT_ATTEMPT',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        'outcome' => array(
            'name' => 'outcome',
            'label' => 'LBL_JOBATTEMPT_OUTCOME',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'errorClass' => array(
            'name' => 'errorClass',
            'label' => 'LBL_JOBATTEMPT_ERROR_CLASS',
            'type' => 'varchar',
            'length' => '30',
            'null' => true,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_JOBATTEMPT_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'durationMs' => array(
            'name' => 'durationMs',
            'label' => 'LBL_JOBATTEMPT_DURATION_MS',
            'type' => 'int',
            'null' => true,
        ),
        'startedAt' => array(
            'name' => 'startedAt',
            'label' => 'LBL_JOBATTEMPT_STARTED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'jobId' => 'index',
        'startedAt' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'job' => array(
                'primaryKey' => 'jobId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Job',
                'relatedKey' => 'id',
            ),
        ),
    ),
    'behaviors' => array(),
    // System work: no project scope, open to the roles granted jobattempt.get (D-008).
    'acl' => [],
);

return $models;
