<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Where Gaia sends its trace spans (OpenTelemetry, OTLP over HTTP).
 *
 * otlpEndpoint: the collector's OTLP/HTTP base URL, e.g. http://p4m-obs:4318 (spans go to <endpoint>/v1/traces).
 * Tracing is off when it is empty: `p4m obs up` sets it locally, the chart in each environment.
 * serviceName and environment become the service.name and deployment.environment.name of every span.
 * exportTimeoutMs bounds one export; a failed export is logged and dropped, never retried.
 */
$config['telemetry'] = array(
    'otlpEndpoint' => getenv('OTEL_EXPORTER_OTLP_ENDPOINT') ?: '',
    'serviceName' => getenv('OTEL_SERVICE_NAME') ?: 'gaia',
    'environment' => getenv('GAIA_ENVIRONMENT') ?: 'local',
    'exportTimeoutMs' => (int) (getenv('OTEL_EXPORTER_OTLP_TIMEOUT') ?: 1000),
);

return $config;
