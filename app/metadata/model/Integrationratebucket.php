<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The token bucket that paces calls to one remote rate limit (Integrations D-011). Written only through
 * Gaia\Libraries\Integrations\Execution\RateBuckets. Internal: no controller, no route, no ACL.
 *
 * - key: `connection:<id>`, or a remote account's key such as `github-installation:<id>`; unique.
 * - millitokens: the tokens left as of refilledAt, in thousandths of a token (one call takes 1000).
 * - refilledAt: when millitokens was last refilled (UTC).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Integrationratebucket'] = array(
    'tableName' => 'integration_rate_buckets',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_INTEGRATIONRATEBUCKET_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'key' => array(
            'name' => 'key',
            'label' => 'LBL_INTEGRATIONRATEBUCKET_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'millitokens' => array(
            'name' => 'millitokens',
            'label' => 'LBL_INTEGRATIONRATEBUCKET_MILLITOKENS',
            'type' => 'int',
            'null' => false,
        ),
        'refilledAt' => array(
            'name' => 'refilledAt',
            'label' => 'LBL_INTEGRATIONRATEBUCKET_REFILLED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'key' => 'unique',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
