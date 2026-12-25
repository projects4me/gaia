<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Capacity;

/**
 * The workflow or the version an estimate was asked for does not exist (or is deleted). Carries which of the two it is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityTargetNotFound extends \InvalidArgumentException
{
    const WORKFLOW = 'workflowId';
    const VERSION = 'workflowVersionId';

    /**
     * @var string
     */
    private $field;

    /**
     * @param string $field self::WORKFLOW or self::VERSION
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
