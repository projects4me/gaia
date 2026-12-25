<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * The one list of retention targets (PP-007), in the order the cleanup runs them, each with its period from
 * config/retention.php and its default. A new kind of history is cleaned up by adding its target here; the runner does
 * not change.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetentionTargets
{
    /**
     * @param  AdapterInterface  $db
     * @param  RetentionSettings $settings
     * @return RetentionTarget[]
     */
    public static function all(AdapterInterface $db, RetentionSettings $settings): array
    {
        return [
            new JobRetention($db, 'jobsSucceeded', 'succeeded', $settings->periodDays('jobsSucceeded', 7)),
            new JobRetention($db, 'jobsCancelled', 'cancelled', $settings->periodDays('jobsCancelled', 7)),
            new JobRetention($db, 'jobsDead', 'dead', $settings->periodDays('jobsDead', 30)),
            new OutboxRetention($db, $settings->periodDays('outboxDispatched', 7)),
            new WorkerRetention($db, $settings->periodDays('workersStopped', 7)),
            new WorkflowRunRetention($db, $settings->periodDays('workflowRuns', 90)),
            new TableRetention(
                $db,
                'deliveriesSucceeded',
                'integration_deliveries',
                'createdAt',
                "outcome IN ('succeeded', 'business_outcome')",
                $settings->periodDays('deliveriesSucceeded', 14)
            ),
            new TableRetention(
                $db,
                'deliveriesFailed',
                'integration_deliveries',
                'createdAt',
                "outcome = 'failed'",
                $settings->periodDays('deliveriesFailed', 30)
            ),
            new TableRetention(
                $db,
                'webhookInbox',
                'integration_inbox',
                'receivedAt',
                "status IN ('processed', 'ignored')",
                $settings->periodDays('webhookInbox', 14)
            ),
            new TableRetention(
                $db,
                'connectionTests',
                'integration_connection_tests',
                'dateCreated',
                'true',
                $settings->periodDays('connectionTests', 30)
            ),
            // Runtime D-013: the hourly counts outlive the outbox and inbox rows they count.
            new TableRetention(
                $db,
                'eventRates',
                'event_rates',
                'hourStart',
                'true',
                $settings->periodDays('eventRates', 90)
            ),
            // Capacity D-002: a capacity estimate is read when the Publish dialog opens, never later.
            new TableRetention(
                $db,
                'capacityEstimates',
                'capacity_estimates',
                'dateCreated',
                'true',
                $settings->periodDays('capacityEstimates', 30)
            ),
            // Integrations D-011: any bucket idle for the period, its connection's deleted or not. A bucket idle for longer
            // than its window has refilled to its burst, which is what a new one starts with, so as long as the period
            // outlasts the longest window (1 day; GitHub's is an hour) a deleted bucket comes back as it was.
            new TableRetention(
                $db,
                'rateBuckets',
                'integration_rate_buckets',
                'refilledAt',
                'true',
                $settings->periodDays('rateBuckets', 1)
            ),
        ];
    }
}
