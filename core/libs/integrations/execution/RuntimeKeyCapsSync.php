<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Runtime\StartupTask;

/**
 * Brings the external lane's key caps in line with the effective limits when a worker starts (Integrations D-006),
 * for connections and workspaces saved before the caps were kept, or while a setting changed.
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
     * @param RuntimeKeyCaps $caps
     */
    public function __construct(RuntimeKeyCaps $caps)
    {
        $this->caps = $caps;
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
        return $this->caps->syncAll();
    }
}
