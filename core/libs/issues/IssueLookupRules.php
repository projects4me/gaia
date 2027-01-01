<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Issues;

/**
 * The rules for an issue's lookup fields, whoever writes the issue (REST, workflows, agents):
 *
 * - priority: a key of the priority catalog; an exact label ("Medium") is stored as its key;
 * - statusId: a live status of the issue's project or a global one; the issue's `status` name follows it;
 * - typeId: a live issue type of the project or a global one;
 * - milestoneId: a live milestone of the project, or empty.
 *
 * A new issue without a priority gets the default one, and one without a status the project's first status
 * (Issues D-001). Owner and assignee membership is not checked here yet.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Issues
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueLookupRules
{
    /**
     * The lookup fields these rules check.
     */
    public const FIELDS = ['priority', 'statusId', 'typeId', 'milestoneId'];

    /**
     * @var IssueLookups
     */
    private $lookups;

    /**
     * @var IssuePriorities
     */
    private $priorities;

    /**
     * @param IssueLookups|null    $lookups
     * @param IssuePriorities|null $priorities
     */
    public function __construct(?IssueLookups $lookups = null, ?IssuePriorities $priorities = null)
    {
        $this->lookups = $lookups ?? new IssueLookups();
        $this->priorities = $priorities ?? new IssuePriorities();
    }

    /**
     * The values a new issue gets for the lookup fields it leaves empty: the default priority, and the status its
     * `status` name names in the project, else the project's first status, with its name.
     *
     * @param  string $projectId
     * @param  array  $values The issue's field values.
     * @return array field => value to set
     */
    public function defaults(string $projectId, array $values): array
    {
        $defaults = [];
        if ($this->isEmpty($values['priority'] ?? null)) {
            $defaults['priority'] = IssuePriorities::DEFAULT;
        }
        if ($this->isEmpty($values['statusId'] ?? null)) {
            // A writer that sends only a status name keeps it when the name is a status of the project.
            $name = $values['status'] ?? null;
            $named = is_scalar($name) && !$this->isEmpty($name);
            $status = $named ? $this->lookups->status($projectId, (string) $name) : null;
            $status = $status ?? $this->lookups->firstStatus($projectId);
            if ($status !== null) {
                $defaults['statusId'] = $status['id'];
                $defaults['status'] = $status['name'];
            }
        }

        return $defaults;
    }

    /**
     * Checks the given lookup fields of an issue in the project. Fields not in FIELDS are ignored.
     *
     * @param  string $projectId
     * @param  array  $values field => value, only the fields to check
     * @return array{values: array, errors: array} values: field => value to store instead (the priority key, the
     *                                             status name); errors: field => one readable message
     */
    public function check(string $projectId, array $values): array
    {
        $result = ['values' => [], 'errors' => []];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $values)) {
                $this->checkField($field, $projectId, $values[$field], $result);
            }
        }

        return $result;
    }

    /**
     * @param  string $field
     * @param  string $projectId
     * @param  mixed  $value
     * @param  array  $result
     * @return void
     */
    private function checkField(string $field, string $projectId, $value, array &$result): void
    {
        $text = is_scalar($value) ? (string) $value : '';
        switch ($field) {
            case 'priority':
                $key = $this->priorities->normalise($value);
                if ($key === null) {
                    $result['errors'][$field] = sprintf(
                        'Priority "%s" is not one of %s.',
                        $text,
                        implode(', ', array_column($this->priorities->all(), 'key'))
                    );
                } elseif ($key !== $value) {
                    $result['values'][$field] = $key;
                }
                return;
            case 'statusId':
                $status = $text === '' ? null : $this->lookups->statusById($projectId, $text);
                if ($status === null) {
                    $result['errors'][$field] = sprintf('Status "%s" is not a status of this project.', $text);
                } else {
                    $result['values']['status'] = $status['name'];
                }
                return;
            case 'typeId':
                if ($text === '' || !$this->lookups->typeInProject($text, $projectId)) {
                    $result['errors'][$field] = sprintf('Type "%s" is not an issue type of this project.', $text);
                }
                return;
            case 'milestoneId':
                if ($text !== '' && !$this->lookups->milestoneInProject($text, $projectId)) {
                    $result['errors'][$field] = sprintf('Milestone "%s" is not a milestone of this project.', $text);
                }
                return;
        }
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private function isEmpty($value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
