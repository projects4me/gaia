<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Where Gaia's application and db logs go.
 *
 * target: stdout (default) writes one JSON object per line to the container log
 * (php://stderr, which reaches `docker logs` under Apache and the CLI), for the
 * OpenTelemetry Collector to ship to Loki. file keeps the plain-text files
 * logs/application.log and logs/db.log.
 */
$config['logging'] = array(
    'target' => getenv('LOG_TARGET') ?: 'stdout',
);

return $config;
