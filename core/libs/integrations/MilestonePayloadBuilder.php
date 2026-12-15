<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The integration payload of a milestone (Integrations D-002).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MilestonePayloadBuilder extends PayloadBuilder
{
    public const FIELDS = [
        'id',
        'name',
        'description',
        'status',
        'milestoneType',
        'startDate',
        'endDate',
        'projectId',
        'dateCreated',
        'dateModified',
    ];

    /**
     * @inheritDoc
     */
    public function resourceType(): string
    {
        return 'Milestone';
    }

    /**
     * @inheritDoc
     */
    public function schemaVersion(): int
    {
        return 1;
    }

    /**
     * @inheritDoc
     */
    public function fields(): array
    {
        return self::FIELDS;
    }
}
