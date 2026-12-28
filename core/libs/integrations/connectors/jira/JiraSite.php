<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorError;

/**
 * A Jira Cloud site: the connection's site URL, held only in the form https://<name>.atlassian.net (so a connection
 * cannot point the connector at another host). The base URL has the lower-cased host and no path, and the host names
 * the site's rate-limit bucket.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class JiraSite
{
    private const PATTERN = '#^https://([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.atlassian\.net)/?\z#Di';

    private string $host;

    private function __construct(string $host)
    {
        $this->host = $host;
    }

    /**
     * @param mixed $url The connection's site URL
     * @return JiraSite|null Null when it is not an https://<name>.atlassian.net URL
     */
    public static function tryFrom($url): ?JiraSite
    {
        if (!is_string($url) || !preg_match(self::PATTERN, trim($url), $match)) {
            return null;
        }

        return new self(strtolower($match[1]));
    }

    /**
     * @param mixed $url
     * @return JiraSite
     * @throws ConnectorError Non-retryable when the URL is not an https://<name>.atlassian.net URL
     */
    public static function from($url): JiraSite
    {
        $site = self::tryFrom($url);
        if ($site === null) {
            throw ConnectorError::needsAttention('The Jira site URL must be https://<name>.atlassian.net.');
        }

        return $site;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function baseUrl(): string
    {
        return 'https://' . $this->host;
    }
}
