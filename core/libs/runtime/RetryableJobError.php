<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A failure that may pass on its own (timeouts, connection resets, 5xx, 408, 425): the job is retried after a backoff
 * until its attempts or its retry window run out (Runtime D-003).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetryableJobError extends JobError
{
    /**
     * {@inheritdoc}
     */
    public function errorClass(): string
    {
        return self::RETRYABLE;
    }
}
