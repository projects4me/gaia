<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\MVC\Models\Workflowversion;

/**
 * Which transform catalog version a run evaluates its expressions with (Transform language §7): the one recorded on
 * the Workflowversion the run is pinned to, so a later catalog change never alters a running workflow. A version
 * published before the catalog was recorded has none and reads as 1; a draft, or a dry run of a draft, has no
 * version and uses the current catalog.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowCatalogVersion
{
    /**
     * The catalog version of rows published before it was recorded.
     */
    public const LEGACY = 1;

    /**
     * @param  string|null $versionId The Workflowversion a run is pinned to; null for a draft
     * @return int
     */
    public function forVersion(?string $versionId): int
    {
        if ($versionId === null || $versionId === '') {
            return TransformCatalog::VERSION;
        }
        $version = $this->find($versionId);

        return $version ? self::of($version->transformCatalogVersion) : self::LEGACY;
    }

    /**
     * @param  string $versionId
     * @return object|null The live version row, or null when there is none
     */
    protected function find(string $versionId): ?object
    {
        $version = Workflowversion::findFirst([
            'columns' => 'transformCatalogVersion',
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $versionId],
        ]);

        return $version ?: null;
    }

    /**
     * The catalog version a stored column value stands for.
     *
     * @param  mixed $stored `Workflowversion.transformCatalogVersion`
     * @return int
     */
    public static function of($stored): int
    {
        return $stored === null || $stored === '' ? self::LEGACY : (int) $stored;
    }
}
