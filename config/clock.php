<?php

/**
 * The clock heartbeat (Schedules D-002).
 *
 * - subscribers: the names Hermes may post clock ticks for
 *   (`POST /api/v1/clocktick`). Each must match a subscriber in Hermes' clock
 *   registry; a tick for any other name is refused.
 */
$config['clock'] = array(
    'subscribers' => array('gaia'),
);

return $config;
