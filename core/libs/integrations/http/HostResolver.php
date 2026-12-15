<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

/**
 * Looks up the IP addresses of a host name, so the guarded client can check every address before it connects and
 * then pin the connection to the one it checked.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface HostResolver
{
    /**
     * The IPv4 and IPv6 addresses of a host name; empty when it has none.
     *
     * @param  string $host a host name, never an IP literal
     * @return string[]
     */
    public function resolve(string $host): array;
}
