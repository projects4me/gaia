<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The integration payload of an issue (Integrations D-002).
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssuePayloadBuilder extends PayloadBuilder
{
    public const FIELDS = [
        'id',
        'issueNumber',
        'subject',
        'description',
        'status',
        'priority',
        'typeId',
        'projectId',
        'milestoneId',
        'parentId',
        'assignee',
        'owner',
        'reportedUser',
        'startDate',
        'endDate',
        'dateCreated',
        'dateModified',
    ];

    /**
     * @inheritDoc
     */
    public function resourceType(): string
    {
        return 'Issue';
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
