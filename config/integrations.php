<?php

/**
 * Integrations: the guarded outbound HTTP client every connector calls through (PP-014, Process Platform §11).
 *
 * http:
 * - allowedHosts: allowlist mode. A comma-separated list of the hosts connectors may reach
 *   (INTEGRATIONS_HTTP_ALLOWED_HOSTS), e.g. "api.github.com,*.atlassian.net"; `*.` matches any subdomain. Empty means
 *   any public host. A listed host is still refused when it resolves to a blocked address.
 * - maxHeaders: the most response header lines (default 100).
 * - maxHeaderBytes: the most bytes of response headers, names and values together (default 64 KB).
 *
 * The timeouts and the response cap are limits of the catalog (external.connectTimeoutSeconds, external.totalTimeoutSeconds,
 * external.responseBytes; config/limits.php, where the INTEGRATIONS_HTTP_* variables are still read as the config layer).
 * The rest is passed through unchecked: HttpLimits and DestinationPolicy validate it and own its defaults.
 */
$integrationsNumber = function ($name) {
    $value = getenv($name);

    return $value === false || trim($value) === '' ? null : $value;
};

$config['integrations'] = array(
    'http' => array(
        'allowedHosts' => (string) getenv('INTEGRATIONS_HTTP_ALLOWED_HOSTS'),
        'maxHeaders' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_HEADERS'),
        'maxHeaderBytes' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_HEADER_BYTES'),
    ),
);

return $config;
