<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents;

use Phalcon\Messages\Message;

/**
 * A Projectai row stand-in for the WorkspaceAiCoverage tests: it counts its
 * saves, and fails them with a message when given one.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
#[\AllowDynamicProperties]
class FakeProjectaiRow
{
    public $id;
    public $projectId;
    public $enabled;
    public $agentId;
    public $deleted = false;
    public $saves = 0;

    /**
     * @var \Throwable|null Thrown by save(), as a database error would be
     */
    public $throws;

    /**
     * @var string|null
     */
    private $refusal;

    /**
     * @param string|null $refusal
     */
    public function __construct($refusal)
    {
        $this->refusal = $refusal;
    }

    /**
     * @return bool
     */
    public function save()
    {
        if ($this->throws !== null) {
            throw $this->throws;
        }
        if ($this->refusal !== null) {
            return false;
        }
        $this->saves++;
        return true;
    }

    /**
     * @return Message[]
     */
    public function getMessages()
    {
        return $this->refusal === null ? [] : [new Message($this->refusal, 'agentId')];
    }
}
