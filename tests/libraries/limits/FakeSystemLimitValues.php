<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Limits;

use Gaia\Libraries\Limits\SystemLimitValues;

/**
 * The system layer with the Settings rows given instead of read from the database; counts the reads.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FakeSystemLimitValues extends SystemLimitValues
{
    /**
     * @var array key => raw value
     */
    public $rows;

    /**
     * @var int
     */
    public $reads = 0;

    public function __construct(array $rows = [], ?callable $now = null)
    {
        parent::__construct($now);
        $this->rows = $rows;
    }

    protected function load(): array
    {
        $this->reads++;

        return $this->rows;
    }
}
