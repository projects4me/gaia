<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * The system schedule registry (Clock D-001): the schedules Gaia itself needs, keyed by name. ScheduleSync makes them
 * Schedule rows when a worker starts: new ones are activated, changed ones updated, and system schedules no longer
 * listed here are disabled.
 *
 * Each entry takes the ScheduleDefinition fields (the name is the key, the owner type is always system):
 * expression or intervalSeconds, timezone, jobKind, lane, payload and misfirePolicy.
 */

return [
    'docs.reconcile' => [
        'intervalSeconds' => 3600,
        'jobKind' => 'docs.reconcile',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    // Integrations D-026: deletes the option lists older than a day.
    'integrationoptionlist.cleanup' => [
        'intervalSeconds' => 86400,
        'jobKind' => 'integrationoptionlist.cleanup',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    // Integrations D-029: deletes the custom field lists older than a day.
    'integrationfieldlist.cleanup' => [
        'intervalSeconds' => 86400,
        'jobKind' => 'integrationfieldlist.cleanup',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    'workflowdryrun.cleanup' => [
        'intervalSeconds' => 86400,
        'jobKind' => 'workflowdryrun.cleanup',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    // PP-007, Runtime D-008: deletes finished jobs and their attempts, dispatched outbox rows and stopped workers.
    'retention.cleanup' => [
        'intervalSeconds' => 86400,
        'jobKind' => 'retention.cleanup',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    // PP-018, Runtime D-017: counts the outbox and webhook inbox rows of each complete hour into event_rates.
    'capacity.eventrates' => [
        'intervalSeconds' => 3600,
        'jobKind' => 'capacity.eventrates',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
    // PP-018, Runtime D-018: recomputes the p50 and p95 cost per node kind and connector operation into cost_profiles.
    'capacity.profiles' => [
        'intervalSeconds' => 86400,
        'jobKind' => 'capacity.profiles',
        'lane' => 'bulk',
        'payload' => [],
        'misfirePolicy' => 'fire_once',
    ],
];
