<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Execution\ExecuteResult;
use Gaia\Libraries\Integrations\Execution\ExecuteStepResumer;

/**
 * A step resumer stub for the integration.execute tests: records each resume (step, result kind, output, error class)
 * and whether it ran inside a transaction on the job's connection.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RecordingStepResumer implements ExecuteStepResumer
{
    /**
     * @var array[]
     */
    public array $calls = [];

    /**
     * @var array<int, string|null> The failure message of each call
     */
    public array $errors = [];

    /**
     * @var bool Whether resuming with a succeeded result throws after recording it, so the job's attempt rolls back
     */
    public bool $failSucceeded = false;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @param \Phalcon\Db\Adapter\AdapterInterface $db The job's connection
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * {@inheritdoc}
     */
    public function resume(string $stepId, ExecuteResult $result): void
    {
        $this->errors[] = $result->error();
        $this->calls[] = [$stepId, $result->kind(), $result->output(), $result->errorClass(), $this->db->isUnderTransaction()];
        if ($this->failSucceeded && $result->kind() === ExecuteResult::SUCCEEDED) {
            throw new \RuntimeException('The step could not be resumed.');
        }
    }
}
