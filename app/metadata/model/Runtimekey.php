<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The settings of one concurrency key of the durable runtime (Runtime D-013): its own cap and its hold. A job's
 * concurrencyKey or groupKey names the key. Written only through Gaia\Libraries\Runtime\JobQueue (setKeyCap, holdKey,
 * releaseKey); the claim reads it. Internal: no controller, no route, no ACL.
 *
 * - key: the exact concurrency key, e.g. connection:<id> or workspace:<id>; unique.
 * - cap: how many jobs carrying the key may be leased at once; overrides the cap of the key's prefix
 *   (config/runtime.php concurrencyCaps). Empty: the prefix cap, else the default cap.
 * - heldUntil: no job carrying the key is claimed before this time (UTC); its jobs stay queued. Empty: not held. A far
 *   future time holds the key until it is released.
 * - reason: why the key is held, e.g. circuit_open.
 * - adaptiveCap: the cap the key's recent calls earned (Integrations D-012): halved on a rate-limited or slow call,
 *   raised by 1 after every AdaptiveConcurrency::HEALTHY_CALLS_PER_STEP healthy calls, up to the cap. The claim uses
 *   the lower of the two. Empty: the cap alone.
 * - healthyStreak: the healthy calls since the adaptive cap last changed.
 *
 * A row with neither a cap, a hold nor an adaptive cap is deleted, so the table holds only keys with a setting.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Runtimekey'] = array(
    'tableName' => 'runtime_keys',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUNTIMEKEY_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'key' => array(
            'name' => 'key',
            'label' => 'LBL_RUNTIMEKEY_KEY',
            'type' => 'varchar',
            'length' => '255',
            'null' => false,
        ),
        'cap' => array(
            'name' => 'cap',
            'label' => 'LBL_RUNTIMEKEY_CAP',
            'type' => 'int',
            'null' => true,
        ),
        'heldUntil' => array(
            'name' => 'heldUntil',
            'label' => 'LBL_RUNTIMEKEY_HELD_UNTIL',
            'type' => 'datetime',
            'null' => true,
        ),
        'reason' => array(
            'name' => 'reason',
            'label' => 'LBL_RUNTIMEKEY_REASON',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
        'adaptiveCap' => array(
            'name' => 'adaptiveCap',
            'label' => 'LBL_RUNTIMEKEY_ADAPTIVE_CAP',
            'type' => 'int',
            'null' => true,
        ),
        'healthyStreak' => array(
            'name' => 'healthyStreak',
            'label' => 'LBL_RUNTIMEKEY_HEALTHY_STREAK',
            'type' => 'int',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // The claim's lookups (a key's cap and hold) and the upserts of setKeyCap, holdKey and releaseKey.
        'key' => 'unique',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
);

return $models;
