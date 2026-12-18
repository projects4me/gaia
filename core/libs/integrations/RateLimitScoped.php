<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * A connector whose remote limit is shared by connections to the same remote account (Integrations D-011), such as the
 * connections of one GitHub App installation. Without it a connection's bucket is `connection:<id>`.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RateLimitScoped
{
    /**
     * @param ConnectorConnection $connection
     * @return string|null The bucket key of the remote account the connection calls, e.g. `github-installation:123`;
     *                     null when the connection names none (its own bucket is used)
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string;
}
