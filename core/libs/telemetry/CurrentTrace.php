<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use Phalcon\Di\Di;
use Phalcon\Di\DiInterface;

/**
 * Looks up the TraceContext of the current request or CLI command.
 *
 * public/index.php and cli.php register it once in the DI as `traceContext`.
 * When none is registered (a unit test, or a failure before the DI was built)
 * the lookups give nothing, so callers send no header and add no id.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CurrentTrace
{
    /**
     * The DI service name of the current TraceContext.
     */
    const SERVICE = 'traceContext';

    /**
     * The current trace context, or null when none is registered.
     *
     * @param DiInterface|null $di defaults to the default DI
     * @return TraceContext|null
     */
    public static function get(?DiInterface $di = null): ?TraceContext
    {
        $di = $di ?? Di::getDefault();
        if ($di === null || !$di->has(self::SERVICE)) {
            return null;
        }
        $context = $di->getShared(self::SERVICE);
        return $context instanceof TraceContext ? $context : null;
    }

    /**
     * The correlation id of the current trace, or null.
     *
     * @param DiInterface|null $di defaults to the default DI
     * @return string|null
     */
    public static function correlationId(?DiInterface $di = null): ?string
    {
        $context = self::get($di);
        return $context === null ? null : $context->correlationId();
    }

    /**
     * Headers that carry the current trace on an outbound call: a child
     * traceparent, or nothing when there is no current trace.
     *
     * @param DiInterface|null $di defaults to the default DI
     * @return array<string, string>
     */
    public static function outboundHeaders(?DiInterface $di = null): array
    {
        $context = self::get($di);
        return $context === null ? [] : ['traceparent' => $context->childTraceparent()];
    }
}
