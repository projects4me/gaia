<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Links;

/**
 * Thrown by LinkStore::link when the remote record is already linked to another Gaia record of the connection
 * (Integrations D-013): a remote record has one Gaia record per connection.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Links
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LinkConflict extends \RuntimeException
{
    /**
     * @param string          $connectionId
     * @param string          $remoteType
     * @param string          $remoteId
     * @param \Throwable|null $previous
     */
    public function __construct(string $connectionId, string $remoteType, string $remoteId, ?\Throwable $previous = null)
    {
        parent::__construct(
            sprintf(
                'Remote record %s %s is already linked to another record of connection %s.',
                $remoteType,
                $remoteId,
                $connectionId
            ),
            0,
            $previous
        );
    }
}
