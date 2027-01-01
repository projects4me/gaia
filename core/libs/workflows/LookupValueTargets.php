<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Issues\IssueLookupRules;
use Gaia\Libraries\Issues\IssueLookups;

/**
 * The literal issue lookup values a step fixes (Workflows D-025), checked at publish so a value that would fail on
 * every run is refused up front:
 * - create_issue: priority, status, typeId;
 * - set_field: its value, when the field is priority, typeId or milestoneId;
 * - set_status: status.
 *
 * Only literals are checked, not brace expressions, `{expr}` trees or other non-text values. A priority is checked
 * against the catalog always. Status, type and milestone are checked against the step's project when it is known
 * (create_issue's literal projectId, else the workflow's scope when it has exactly one project); otherwise a status
 * must exist in some project of the scope or globally, and type and milestone are skipped. The rules themselves are
 * IssueLookupRules (priority, type, milestone) and IssueLookups::status, which takes a name or an id as the steps do
 * (the statusId rule takes ids only). A status is not judged when no project is known and the scope is empty.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LookupValueTargets
{
    /**
     * @var IssueLookupRules
     */
    private $rules;

    /**
     * @var IssueLookups
     */
    private $lookups;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @param IssueLookupRules|null    $rules
     * @param IssueLookups|null        $lookups
     * @param WorkflowGraphReader|null $graph Reads the workflow's scope
     */
    public function __construct(?IssueLookupRules $rules = null, ?IssueLookups $lookups = null, ?WorkflowGraphReader $graph = null)
    {
        $this->rules = $rules ?? new IssueLookupRules();
        $this->lookups = $lookups ?? new IssueLookups();
        $this->graph = $graph ?? new WorkflowGraphReader();
    }

    /**
     * The problems with the draft's lookup values, empty when there are none.
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    public function errors(string $workflowId, array $nodes): array
    {
        $steps = array_filter($nodes, function (array $node) {
            return $node['category'] === NodeKindCatalog::ACTION
                && in_array($node['kind'], ['create_issue', 'set_field', 'set_status'], true);
        });
        if ($steps === []) {
            return [];
        }
        $workflow = $this->graph->workflow($workflowId);
        $scope = $workflow['scope'] ?? [];
        $errors = [];
        foreach ($steps as $node) {
            $config = is_array($node['config']) ? $node['config'] : [];
            foreach ($this->stepErrors($node['kind'], $config, $scope) as $error) {
                $errors[] = "Step '{$node['name']}': {$error}";
            }
        }

        return $errors;
    }

    /**
     * @param  string   $kind
     * @param  array    $config
     * @param  string[] $scope The workflow's project ids
     * @return string[]
     */
    private function stepErrors(string $kind, array $config, array $scope): array
    {
        $errors = [];
        switch ($kind) {
            case 'create_issue':
                $projectId = self::literal($config['projectId'] ?? null) ?? self::scopeProject($scope);
                foreach (['priority' => 'priority', 'status' => 'statusId', 'typeId' => 'typeId'] as $name => $field) {
                    $this->add($errors, $name, $field, self::literal($config[$name] ?? null), $projectId, $scope);
                }
                break;
            case 'set_status':
                $projectId = self::scopeProject($scope);
                $this->add($errors, 'status', 'statusId', self::literal($config['status'] ?? null), $projectId, $scope);
                break;
            case 'set_field':
                $field = self::literal($config['field'] ?? null);
                if (in_array($field, ['priority', 'typeId', 'milestoneId'], true)) {
                    $projectId = self::scopeProject($scope);
                    $this->add($errors, 'value', $field, self::literal($config['value'] ?? null), $projectId, $scope);
                }
                break;
        }

        return $errors;
    }

    /**
     * Adds the error for one literal value, if any.
     *
     * @param  string[]    $errors  By reference
     * @param  string      $setting The config setting that holds the value
     * @param  string      $field   The issue lookup field (IssueLookupRules::FIELDS)
     * @param  string|null $value   The literal, null when unset or not literal
     * @param  string|null $project The step's project, null when unknown
     * @param  string[]    $scope
     * @return void
     */
    private function add(array &$errors, string $setting, string $field, ?string $value, ?string $project, array $scope): void
    {
        if ($value === null) {
            return;
        }
        $message = $field === 'statusId' ? $this->statusError($value, $project, $scope) : $this->ruleError($field, $value, $project);
        if ($message !== null) {
            $errors[] = "config.{$setting}: {$message}";
        }
    }

    /**
     * A status is an id or a name (as the steps take it); with no known project it must exist in a project of the scope
     * or globally.
     *
     * @param  string      $value
     * @param  string|null $project
     * @param  string[]    $scope
     * @return string|null
     */
    private function statusError(string $value, ?string $project, array $scope): ?string
    {
        // A workflow with no project in scope can run against any project, so nothing can be judged.
        if ($project === null && $scope === []) {
            return null;
        }
        // status() falls back to the global statuses, so '' looks at those alone.
        $projects = $project !== null ? [$project] : array_merge($scope, ['']);
        foreach ($projects as $id) {
            if ($this->lookups->status($id, $value) !== null) {
                return null;
            }
        }

        return $project !== null
            ? sprintf('Status "%s" is not a status of project %s.', $value, $project)
            : sprintf('Status "%s" is not a status of any project of the workflow or a global one.', $value);
    }

    /**
     * @param  string      $field priority, typeId or milestoneId
     * @param  string      $value
     * @param  string|null $project
     * @return string|null
     */
    private function ruleError(string $field, string $value, ?string $project): ?string
    {
        // Type and milestone need a project to be judged against; the priority does not.
        if ($field !== 'priority' && $project === null) {
            return null;
        }
        $result = $this->rules->check($project ?? '', [$field => $value]);

        return $result['errors'][$field] ?? null;
    }

    /**
     * The project a workflow's steps target when its scope has exactly one.
     *
     * @param  string[] $scope
     * @return string|null
     */
    private static function scopeProject(array $scope): ?string
    {
        return count($scope) === 1 ? $scope[0] : null;
    }

    /**
     * A setting's literal text, null when it is unset, blank, an expression, a template or not text.
     *
     * @param  mixed $value
     * @return string|null
     */
    private static function literal($value): ?string
    {
        if (!is_string($value) || trim($value) === '' || strpos($value, '{') !== false) {
            return null;
        }

        return trim($value);
    }
}
