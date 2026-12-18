<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Runtime\StartupTask;

/**
 * Brings the external lane's key caps in line with the effective limits when a worker starts (Integrations D-006),
 * for connections and workspaces saved before the caps were kept, or while a setting changed, and the connections'
 * holds in line with their status and circuit (D-009), e.g. for a connection paused before holds were kept.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeKeyCapsSync implements StartupTask
{
    /**
     * @var RuntimeKeyCaps
     */
    private $caps;

    /**
     * @var ConnectionKeyHolds|null
     */
    private $holds;

    /**
     * @param RuntimeKeyCaps          $caps
     * @param ConnectionKeyHolds|null $holds Null syncs the caps only
     */
    public function __construct(RuntimeKeyCaps $caps, ?ConnectionKeyHolds $holds = null)
    {
        $this->caps = $caps;
        $this->holds = $holds;
    }

    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'runtime key caps';
    }

    /**
     * {@inheritdoc}
     */
    public function run()
    {
        return $this->caps->syncAll() + ($this->holds === null ? 0 : $this->holds->syncAll());
    }
}
