<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One connector call of an integration.execute job (Integrations D-006): the connection, the job and its attempt, the
 * workflow run step that made the call (stepId, null for a call made outside a step and for rows from before the
 * field), the operation, how it ended (outcome succeeded, business_outcome or failed; the business outcome; the error class and a
 * masked error), what the remote system answered (HTTP status, its request id, a size-capped excerpt of the body with
 * secrets masked) and how long it took. Written by Gaia\Libraries\Integrations\Execution\DeliveryLog, never through the API:
 * the resource is read-only, read by workspace admins (IntegrationdeliveryController). Times are UTC.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationdelivery'] = array(
    'tableName' => 'integration_deliveries',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATIONDELIVERY_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'connectionId' => array(
            'name' => 'connectionId',
            'label' => 'LBL_INTEGRATIONDELIVERY_CONNECTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'jobId' => array(
            'name' => 'jobId',
            'label' => 'LBL_INTEGRATIONDELIVERY_JOB_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'stepId' => array(
            'name' => 'stepId',
            'label' => 'LBL_INTEGRATIONDELIVERY_STEP_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'attempt' => array(
            'name' => 'attempt',
            'label' => 'LBL_INTEGRATIONDELIVERY_ATTEMPT',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        'operation' => array(
            'name' => 'operation',
            'label' => 'LBL_INTEGRATIONDELIVERY_OPERATION',
            'type' => 'varchar',
            'length' => '100',
            'null' => false,
        ),
        'outcome' => array(
            'name' => 'outcome',
            'label' => 'LBL_INTEGRATIONDELIVERY_OUTCOME',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'businessOutcome' => array(
            'name' => 'businessOutcome',
            'label' => 'LBL_INTEGRATIONDELIVERY_BUSINESS_OUTCOME',
            'type' => 'varchar',
            'length' => '100',
            'null' => true,
        ),
        'errorClass' => array(
            'name' => 'errorClass',
            'label' => 'LBL_INTEGRATIONDELIVERY_ERROR_CLASS',
            'type' => 'varchar',
            'length' => '30',
            'null' => true,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_INTEGRATIONDELIVERY_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'httpStatus' => array(
            'name' => 'httpStatus',
            'label' => 'LBL_INTEGRATIONDELIVERY_HTTP_STATUS',
            'type' => 'int',
            'null' => true,
        ),
        'remoteRequestId' => array(
            'name' => 'remoteRequestId',
            'label' => 'LBL_INTEGRATIONDELIVERY_REMOTE_REQUEST_ID',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'responseExcerpt' => array(
            'name' => 'responseExcerpt',
            'label' => 'LBL_INTEGRATIONDELIVERY_RESPONSE_EXCERPT',
            'type' => 'text',
            'null' => true,
        ),
        'durationMs' => array(
            'name' => 'durationMs',
            'label' => 'LBL_INTEGRATIONDELIVERY_DURATION_MS',
            'type' => 'int',
            'null' => true,
        ),
        'createdAt' => array(
            'name' => 'createdAt',
            'label' => 'LBL_INTEGRATIONDELIVERY_CREATED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'connectionId' => 'index',
        'jobId' => 'index',
        'stepId' => 'index',
        // The retention cleanup deletes deliveries by age (Runtime D-011).
        'createdAt' => 'index',
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'connection' => array(
                'primaryKey' => 'connectionId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Integrationconnection',
                'relatedKey' => 'id',
            ),
            'job' => array(
                'primaryKey' => 'jobId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Job',
                'relatedKey' => 'id',
            ),
            'step' => array(
                'primaryKey' => 'stepId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrunstep',
                'relatedKey' => 'id',
            ),
        ),
    ),
    'behaviors' => array(),
    // Read by workspace admins (workspace.update on top of integrationdelivery.get), checked by the controller.
    'acl' => [],
);

return $models;
