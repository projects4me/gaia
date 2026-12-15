<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * The integration.execute job (Integrations D-005): one call of a connection's operation, on the external lane, with
 * the concurrency key connection:<id>, so the calls of one connection are capped by the runtime's connection: prefix
 * (config/runtime.php). Whoever queues a call (the connector_action node) builds the job here, so the kind, lane and
 * key are named in one place.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class IntegrationExecuteJob
{
    public const KIND = 'integration.execute';

    public const LANE = SideEffectClass::LANE_EXTERNAL;

    /**
     * The concurrency key prefix of a connection's calls; config/runtime.php caps it.
     */
    public const CONCURRENCY_PREFIX = 'connection:';

    /**
     * The job of one call.
     *
     * @param ExecuteRequest $request What to call, and the step to resume
     * @param array $options NewJob options (runId, traceparent, maxAttempts, idempotencyKey, ...); the lane, kind and
     *                       concurrency key are this job's own
     * @return NewJob
     */
    public static function newJob(ExecuteRequest $request, array $options = []): NewJob
    {
        $options['concurrencyKey'] = self::concurrencyKey($request->connectionId());
        if ($request->stepId() !== null) {
            $options['stepId'] = $request->stepId();
        }

        return new NewJob(self::LANE, self::KIND, $request->toPayload(), $options);
    }

    /**
     * @param string $connectionId
     * @return string
     */
    public static function concurrencyKey(string $connectionId): string
    {
        return self::CONCURRENCY_PREFIX . $connectionId;
    }
}
