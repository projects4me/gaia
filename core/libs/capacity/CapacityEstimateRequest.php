<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * Turns the body of a Capacityestimate create into its stored verdict (Capacity D-002): checks the ids, asks the
 * CapacityEstimator and encodes its result. A missing workflow id is a refusal; a workflow or version the caller cannot
 * see (missing, deleted, other workspace) is refused the same way, as the estimator reads through the models.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityEstimateRequest
{
    /**
     * @var CapacityEstimator
     */
    private $estimator;

    /**
     * @param CapacityEstimator|null $estimator
     */
    public function __construct(?CapacityEstimator $estimator = null)
    {
        $this->estimator = $estimator ?? CapacityEstimator::create();
    }

    /**
     * @param  mixed $workflowId
     * @param  mixed $versionId Null or empty for the draft
     * @return array{workflowId: string, workflowVersionId: string|null, verdict: string}
     * @throws CapacityEstimateRefusal
     */
    public function prepare($workflowId, $versionId): array
    {
        $workflowId = is_scalar($workflowId) ? trim((string) $workflowId) : '';
        if ($workflowId === '') {
            throw new CapacityEstimateRefusal('workflowId', 'workflowId is required.');
        }
        if ($versionId !== null && !is_string($versionId)) {
            throw new CapacityEstimateRefusal('workflowVersionId', 'workflowVersionId must be a version id or empty.');
        }
        $versionId = $versionId !== null && trim($versionId) !== '' ? trim($versionId) : null;
        try {
            $estimate = $this->estimator->estimate($workflowId, $versionId);
        } catch (CapacityTargetNotFound $missing) {
            throw new CapacityEstimateRefusal($missing->field(), $missing->getMessage());
        }
        try {
            $verdict = json_encode($estimate, JSON_THROW_ON_ERROR);
        } catch (\JsonException $unencodable) {
            throw new CapacityEstimateRefusal('workflowId', 'The estimate could not be encoded.');
        }

        return [
            'workflowId' => $workflowId,
            'workflowVersionId' => $versionId,
            'verdict' => $verdict,
        ];
    }
}
