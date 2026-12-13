<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A failure that retrying cannot fix (400, 404, 422, mapping errors): the job is dead at once (Runtime D-003).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class NonRetryableJobError extends JobError
{
    /**
     * {@inheritdoc}
     */
    public function errorClass(): string
    {
        return self::NON_RETRYABLE;
    }
}
