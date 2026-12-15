<?php

/**
 * Integrations: the guarded outbound HTTP client every connector calls through (PP-014, Process Platform §11).
 *
 * http:
 * - allowedHosts: allowlist mode. A comma-separated list of the hosts connectors may reach
 *   (INTEGRATIONS_HTTP_ALLOWED_HOSTS), e.g. "api.github.com,*.atlassian.net"; `*.` matches any subdomain. Empty means
 *   any public host. A listed host is still refused when it resolves to a blocked address.
 * - connectTimeoutSeconds: how long a connection may take to open (default 3).
 * - timeoutSeconds: how long a whole call may take (default 15).
 * - maxTimeoutSeconds: the most a connector's limits() may raise either timeout to (default 60).
 * - maxResponseBytes: the largest response body read (default 5 MB).
 * - maxResponseBytesCeiling: the most a connector's limits() may raise maxResponseBytes to (default 20 MB).
 * - maxHeaders: the most response header lines (default 100).
 * - maxHeaderBytes: the most bytes of response headers, names and values together (default 64 KB).
 *
 * These are passed through unchecked: HttpLimits and DestinationPolicy validate them and own their defaults.
 */
$integrationsNumber = function ($name) {
    $value = getenv($name);

    return $value === false || trim($value) === '' ? null : $value;
};

$config['integrations'] = array(
    'http' => array(
        'allowedHosts' => (string) getenv('INTEGRATIONS_HTTP_ALLOWED_HOSTS'),
        'connectTimeoutSeconds' => $integrationsNumber('INTEGRATIONS_HTTP_CONNECT_TIMEOUT_SECONDS'),
        'timeoutSeconds' => $integrationsNumber('INTEGRATIONS_HTTP_TIMEOUT_SECONDS'),
        'maxTimeoutSeconds' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_TIMEOUT_SECONDS'),
        'maxResponseBytes' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_RESPONSE_BYTES'),
        'maxResponseBytesCeiling' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_RESPONSE_BYTES_CEILING'),
        'maxHeaders' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_HEADERS'),
        'maxHeaderBytes' => $integrationsNumber('INTEGRATIONS_HTTP_MAX_HEADER_BYTES'),
    ),
);

return $config;
