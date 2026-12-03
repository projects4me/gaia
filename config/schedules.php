<?php

/**
 * Schedule handlers (Schedules D-001).
 *
 * - handlerDeadlineSeconds: how long one tick's handler may run before it must
 *   stop cleanly; the next tick continues.
 */
$seconds = filter_var(getenv('SCHEDULE_HANDLER_DEADLINE_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$config['schedules'] = array(
    'handlerDeadlineSeconds' => $seconds === false ? 20 : $seconds,
);

return $config;
