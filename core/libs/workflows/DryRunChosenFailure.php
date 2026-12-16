<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Runtime\JobError;

/**
 * The failure a caller chose for a connector step of a dry run (`error:<class>` in outcomes), so the step goes on by
 * the error port a real failure of that class would take (Workflows D-008, D-013).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunChosenFailure extends JobError
{
    /**
     * @var string
     */
    private $class;

    /**
     * @param string $class One of ErrorPorts::CLASSES
     */
    public function __construct(string $class)
    {
        parent::__construct("The dry run chose a {$class} failure for this step.");
        $this->class = $class;
    }

    /**
     * {@inheritdoc}
     */
    public function errorClass(): string
    {
        return $this->class;
    }
}
