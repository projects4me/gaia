<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * A capacity estimate request that is refused, with the field it is about.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityEstimateRefusal extends \RuntimeException
{
    /**
     * @var string
     */
    private $field;

    /**
     * @param string $field
     * @param string $message
     */
    public function __construct(string $field, string $message)
    {
        parent::__construct($message);
        $this->field = $field;
    }

    /**
     * @return string
     */
    public function field(): string
    {
        return $this->field;
    }
}
