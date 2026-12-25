<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

use Gaia\Exception\CapacityRefused;

/**
 * Checks the projected load of a workflow's draft before it is published (PP-018 §6.3, Workflows D-001): a draft that
 * fits publishes; one near the limit (`capacity.warnPercent`) publishes only when the publisher confirms the load;
 * one above the ceiling (`capacity.ceilingPercent`) never does. The check fails open: when the estimator throws, the
 * verdict is `unknown` with the error and the publish goes on, so a broken estimate never blocks a publish.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PublishCapacityCheck
{
    /**
     * The verdict stored when the estimator failed.
     */
    public const UNKNOWN = 'unknown';

    /**
     * The `error` stored with an `unknown` verdict; the estimator's own message stays in the log.
     */
    public const ESTIMATE_FAILED = 'The capacity estimate failed.';

    /**
     * @var CapacityEstimator|null
     */
    private $estimator;

    /**
     * @param CapacityEstimator|null $estimator The application's estimator (`CapacityEstimator::create`) when null
     */
    public function __construct(?CapacityEstimator $estimator = null)
    {
        $this->estimator = $estimator;
    }

    /**
     * The verdict to store on the version the draft is published as.
     *
     * @param string $workflowId
     * @param bool $confirmed Whether the publisher confirmed a load near the limit (`confirmLoad: true`)
     * @param string|null $userId Who publishes
     * @return array The estimate (`CapacityEstimator::estimate`) and `confirmedBy` (the user who confirmed a load
     *     near the limit, else null), or `{verdict: unknown, error, confirmedBy: null}` when the estimator failed
     * @throws CapacityRefused 409 near the limit without a confirmation, 422 above the ceiling
     */
    public function check(string $workflowId, bool $confirmed, ?string $userId): array
    {
        try {
            $estimate = $this->estimator()->estimate($workflowId, null);
        } catch (\Throwable $e) {
            $this->logFailure($workflowId, $e);

            return ['verdict' => self::UNKNOWN, 'error' => self::ESTIMATE_FAILED, 'confirmedBy' => null];
        }

        $verdict = (string) ($estimate['verdict'] ?? CapacityVerdict::FITS);
        if ($verdict === CapacityVerdict::EXCEEDS) {
            throw CapacityRefused::exceeds($estimate);
        }
        if ($verdict === CapacityVerdict::NEAR && !$confirmed) {
            throw CapacityRefused::near($estimate);
        }

        return $estimate + ['confirmedBy' => $verdict === CapacityVerdict::NEAR ? $userId : null];
    }

    /**
     * @return CapacityEstimator
     */
    private function estimator(): CapacityEstimator
    {
        if ($this->estimator === null) {
            $this->estimator = CapacityEstimator::create();
        }

        return $this->estimator;
    }

    /**
     * @param string $workflowId
     * @param \Throwable $e
     * @return void
     */
    private function logFailure(string $workflowId, \Throwable $e): void
    {
        $logger = $GLOBALS['logger'] ?? null;
        if (is_object($logger) && method_exists($logger, 'warning')) {
            $logger->warning(
                'Gaia.capacity.publish: the estimate of workflow ' . $workflowId . ' failed, published with verdict unknown: '
                . get_class($e) . ': ' . $e->getMessage()
            );
        }
    }
}
