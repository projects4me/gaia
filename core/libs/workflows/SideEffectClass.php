<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * What a workflow step does to the world, which decides the lane the durable
 * runtime runs it on: pure and internal writes on the internal lane, external
 * reads and writes on the external lane, agent steps on the agent lane. A
 * timer step only waits: it is taken on the internal lane and its timer job
 * runs there too.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SideEffectClass
{
    public const PURE = 'pure';
    public const INTERNAL_WRITE = 'internal_write';
    public const EXTERNAL_READ = 'external_read';
    public const EXTERNAL_WRITE = 'external_write';
    public const AGENT = 'agent';
    public const WAIT = 'wait';

    public const LANE_INTERNAL = 'internal';
    public const LANE_EXTERNAL = 'external';
    public const LANE_AGENT = 'agent';

    private const LANES = [
        self::PURE => self::LANE_INTERNAL,
        self::INTERNAL_WRITE => self::LANE_INTERNAL,
        self::EXTERNAL_READ => self::LANE_EXTERNAL,
        self::EXTERNAL_WRITE => self::LANE_EXTERNAL,
        self::AGENT => self::LANE_AGENT,
        self::WAIT => self::LANE_INTERNAL,
    ];

    /**
     * @return string[]
     */
    public static function all()
    {
        return array_keys(self::LANES);
    }

    /**
     * @param  string $class
     * @return bool
     */
    public static function isValid($class)
    {
        return is_string($class) && isset(self::LANES[$class]);
    }

    /**
     * The lane a step of this class runs on.
     *
     * @param  string $class
     * @return string
     * @throws \InvalidArgumentException When the class is unknown.
     */
    public static function lane($class)
    {
        if (!self::isValid($class)) {
            throw new \InvalidArgumentException('Unknown side-effect class ' . var_export($class, true) . '.');
        }

        return self::LANES[$class];
    }
}
