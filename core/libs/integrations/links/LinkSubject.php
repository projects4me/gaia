<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Links;

/**
 * The Gaia record a connector call creates or targets a remote record for (Integrations D-014): its model name and id,
 * the Gaia side of an integration_links row. A connector_action step names its run's record.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Links
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class LinkSubject
{
    private string $entityType;
    private string $localId;

    /**
     * @param string $entityType The Gaia model name, e.g. Issue
     * @param string $localId Both are kept trimmed, so a stray space finds the same link
     * @throws \InvalidArgumentException When either is blank
     */
    public function __construct(string $entityType, string $localId)
    {
        if (trim($entityType) === '' || trim($localId) === '') {
            throw new \InvalidArgumentException('A link subject needs an entity type and a local id.');
        }
        $this->entityType = trim($entityType);
        $this->localId = trim($localId);
    }

    /**
     * The subject of a pair that may be missing.
     *
     * @param mixed $entityType
     * @param mixed $localId
     * @return LinkSubject|null Null unless both are non-blank strings
     */
    public static function maybe($entityType, $localId): ?LinkSubject
    {
        if (!is_string($entityType) || !is_string($localId) || trim($entityType) === '' || trim($localId) === '') {
            return null;
        }

        return new self($entityType, $localId);
    }

    public function entityType(): string
    {
        return $this->entityType;
    }

    public function localId(): string
    {
        return $this->localId;
    }

    /**
     * @return array{entityType: string, localId: string}
     */
    public function toArray(): array
    {
        return ['entityType' => $this->entityType, 'localId' => $this->localId];
    }
}
