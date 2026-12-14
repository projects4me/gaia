<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * What publishing a workflow's draft would do (PP-015): the draft's snapshot and hash, the problems that keep it from
 * running, and the latest version it is compared with. A draft whose hash equals the latest version's is no change;
 * otherwise it becomes the next number, above both the latest version and the workflow's current `version`.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowPublication
{
    /**
     * @var array
     */
    private $snapshot;

    /**
     * @var string
     */
    private $hash;

    /**
     * @var string[]
     */
    private $errors;

    /**
     * @var array|null
     */
    private $latest;

    /**
     * @var int
     */
    private $floor;

    /**
     * @param array      $snapshot The draft's graph (`WorkflowSnapshot::build`)
     * @param string     $hash     Its hash
     * @param string[]   $errors   What keeps it from running (`WorkflowGraph::errors`)
     * @param array|null $latest   The latest version as ['id', 'number', 'graphHash'], null when there is none
     * @param int        $floor    The workflow's current `version`: a new number is above it too, so a workflow
     *                             counted before versions were stored never reuses a number
     */
    public function __construct(array $snapshot, string $hash, array $errors, ?array $latest, int $floor = 0)
    {
        $this->snapshot = $snapshot;
        $this->hash = $hash;
        $this->errors = array_values($errors);
        $this->latest = $latest;
        $this->floor = $floor;
    }

    /**
     * @return array
     */
    public function snapshot(): array
    {
        return $this->snapshot;
    }

    /**
     * @return string
     */
    public function hash(): string
    {
        return $this->hash;
    }

    /**
     * @return string[]
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Whether the draft differs from the latest version (always, when there is none).
     *
     * @return bool
     */
    public function isChange(): bool
    {
        return $this->latest === null || (string) $this->latest['graphHash'] !== $this->hash;
    }

    /**
     * The latest version's number, 0 when there is none.
     *
     * @return int
     */
    public function latestNumber(): int
    {
        return $this->latest === null ? 0 : (int) $this->latest['number'];
    }

    /**
     * The version the workflow runs once this is applied: for a change, a new number above the latest version and
     * the workflow's current one; else the latest.
     *
     * @return int
     */
    public function number(): int
    {
        return $this->isChange() ? max($this->latestNumber(), $this->floor) + 1 : $this->latestNumber();
    }

    /**
     * Why the draft cannot be published as a new version, empty when it can.
     *
     * @return string[]
     */
    public function refusals(): array
    {
        if ($this->errors !== []) {
            return $this->errors;
        }

        return $this->isChange() ? [] : ['No changes since version ' . $this->latestNumber() . '.'];
    }
}
