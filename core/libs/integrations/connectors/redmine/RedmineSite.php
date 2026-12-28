<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

use Gaia\Libraries\Integrations\ConnectorError;

/**
 * A Redmine instance: the connection's base URL, held as https://<host>[:port][/path] with no credentials, query or
 * fragment, so the connector can only call the address the admin gave. The base URL has the lower-cased host and no
 * trailing slash. Whether a private-network host is reachable is the guarded client's decision (Integrations D-024).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RedmineSite
{
    private const PATTERN = '#^https://([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(:[0-9]{1,5})?((?:/[A-Za-z0-9._~-]+)*)/?\z#Di';

    private string $baseUrl;
    private string $host;

    private function __construct(string $baseUrl, string $host)
    {
        $this->baseUrl = $baseUrl;
        $this->host = $host;
    }

    /**
     * @param mixed $url The connection's base URL
     * @return RedmineSite|null Null when it is not an https URL of the accepted form
     */
    public static function tryFrom($url): ?RedmineSite
    {
        if (!is_string($url) || !preg_match(self::PATTERN, trim($url), $match)) {
            return null;
        }
        $host = strtolower($match[1]);

        return new self('https://' . $host . $match[2] . $match[3], $host);
    }

    /**
     * @param mixed $url
     * @return RedmineSite
     * @throws ConnectorError Needs attention when the URL is not an https URL of the accepted form
     */
    public static function from($url): RedmineSite
    {
        $site = self::tryFrom($url);
        if ($site === null) {
            throw ConnectorError::needsAttention('The Redmine base URL must be an https URL such as https://redmine.example.com.');
        }

        return $site;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function host(): string
    {
        return $this->host;
    }
}
