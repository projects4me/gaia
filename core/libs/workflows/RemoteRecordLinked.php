<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A step was to create a record for the run's remote record, which is already linked to a Gaia record of its
 * connection (Integrations D-027): the step creates nothing and fails non_retryable, reporting the linked record as
 * `linked` {entityType, localId, remoteType, remoteId}.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteRecordLinked extends WorkflowStepException
{
    /**
     * @var array entityType, localId, remoteType, remoteId
     */
    private $linked;

    /**
     * @param array           $linked   entityType, localId, remoteType, remoteId of the existing link.
     * @param \Throwable|null $previous
     */
    public function __construct(array $linked, ?\Throwable $previous = null)
    {
        parent::__construct(
            sprintf(
                'Remote record %s %s is already linked to %s %s.',
                $linked['remoteType'],
                $linked['remoteId'],
                $linked['entityType'],
                $linked['localId']
            ),
            0,
            $previous
        );
        $this->linked = $linked;
    }

    /**
     * {@inheritdoc}
     */
    public function outputs()
    {
        return ['linked' => $this->linked];
    }
}
