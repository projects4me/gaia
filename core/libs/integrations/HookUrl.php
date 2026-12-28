<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Where an external system posts a connection's webhook deliveries (Integrations D-007), as a path on this API:
 * `/api/v1/integrationhook?connection=<id>&secret=<secret>`. The client prefixes the API's public address, which it
 * already knows, so Gaia needs no setting for it. The connection and secret travel in the query string, so the
 * endpoint stays one standard resource route.
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HookUrl
{
    public const PATH = '/api/v1/integrationhook';
    public const CONNECTION = 'connection';
    public const SECRET = 'secret';
    /**
     * The Integrationwebhook a registered webhook's deliveries are for (D-018); Gaia adds it to the URL it registers.
     */
    public const WEBHOOK = 'webhook';

    /**
     * @param string $connectionId
     * @param string $secret The plain hook secret
     * @return string
     */
    public static function build(string $connectionId, string $secret): string
    {
        return self::PATH . '?' . http_build_query([self::CONNECTION => $connectionId, self::SECRET => $secret], '', '&', PHP_QUERY_RFC3986);
    }
}
