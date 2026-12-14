<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A workflow's kind (Workflows D-005): a business workflow or an integration
 * flow. Both run on the same runtime, which ignores the kind; the kind is set
 * when the workflow is created and never changes.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowKind
{
    public const BUSINESS = 'business';
    public const INTEGRATION_FLOW = 'integration_flow';

    public const ALL = [self::BUSINESS, self::INTEGRATION_FLOW];

    public const UNKNOWN = 'kind must be one of business, integration_flow.';
    public const FIXED = 'The kind of a workflow cannot be changed.';

    /**
     * The kind a new workflow gets: the given one, or business when none is given.
     *
     * @param  mixed $kind
     * @return mixed
     */
    public static function orDefault($kind)
    {
        return ($kind === null || $kind === '') ? self::BUSINESS : $kind;
    }

    /**
     * @param  mixed $kind
     * @return bool
     */
    public static function isKnown($kind)
    {
        return in_array($kind, self::ALL, true);
    }

    /**
     * Whether a save changes the stored kind. A row stored without a kind
     * (before the column existed) reads as business. A value that is not a
     * string counts as a change.
     *
     * @param  array $snapshot
     * @param  mixed $kind
     * @return bool
     */
    public static function isChange(array $snapshot, $kind)
    {
        if (!array_key_exists('kind', $snapshot)) {
            return false;
        }

        if (!is_string($kind) && $kind !== null) {
            return true;
        }

        return (string) self::orDefault($snapshot['kind']) !== (string) self::orDefault($kind);
    }

    /**
     * @param  mixed $kind
     * @return bool
     */
    public static function isIntegrationFlow($kind)
    {
        return $kind === self::INTEGRATION_FLOW;
    }
}
