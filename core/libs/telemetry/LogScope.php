<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

/**
 * The request-wide fields of a log entry: the correlation id of the current
 * trace and the signed-in user.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LogScope
{
    /**
     * @var TraceContext|null the request's trace, when known before the DI is built
     */
    private $trace;

    /**
     * @param TraceContext|null $trace the request's trace; when null, the one registered in the DI
     */
    public function __construct(?TraceContext $trace = null)
    {
        $this->trace = $trace;
    }

    /**
     * The fields known now, without nulls: correlation_id and user_id.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        $fields = [];
        $correlationId = $this->trace !== null ? $this->trace->correlationId() : CurrentTrace::correlationId();
        if ($correlationId !== null) {
            $fields['correlation_id'] = $correlationId;
        }
        $user = $GLOBALS['currentUser'] ?? null;
        if (is_object($user) && isset($user->id) && $user->id !== '') {
            $fields['user_id'] = (string) $user->id;
        }
        return $fields;
    }
}
