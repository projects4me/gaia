<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The project and issue type a `create_issue` step may name (Workflows D-022):
 * - in an integration flow the step needs `projectId`, because its runs have no project of their own;
 * - a project the step names must be in the workflow's workspace (when the workflow has one);
 * - an issue type the step names must be the project's own or a shared one (no project).
 * The node's save and publish check the literal settings (configError, errors); a run checks the values its
 * expressions gave (projectError, typeError).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CreateIssueTargets
{
    public const KIND = 'create_issue';

    /**
     * The refusal of a create_issue step without a project in an integration flow.
     */
    public const PROJECT_REQUIRED = 'A create_issue step in an integration flow needs config.projectId.';

    /**
     * @var WorkflowRecords
     */
    private $records;

    /**
     * @var WorkflowGraphReader
     */
    private $graph;

    /**
     * @param WorkflowRecords|null     $records Reads projects and issue types
     * @param WorkflowGraphReader|null $graph   Reads the workflow's kind and workspace
     */
    public function __construct(?WorkflowRecords $records = null, ?WorkflowGraphReader $graph = null)
    {
        $this->records = $records ?: new WorkflowRecords();
        $this->graph = $graph ?: new WorkflowGraphReader();
    }

    /**
     * Whether the node is a create_issue step.
     *
     * @param  string $category
     * @param  string $kind
     * @return bool
     */
    public static function applies($category, $kind): bool
    {
        return $category === NodeKindCatalog::ACTION && $kind === self::KIND;
    }

    /**
     * The problems with the draft's create_issue steps, empty when there are none.
     *
     * @param  string  $workflowId
     * @param  array[] $nodes
     * @return string[]
     */
    public function errors(string $workflowId, array $nodes): array
    {
        $steps = array_values(array_filter($nodes, function (array $node) {
            return self::applies($node['category'], $node['kind']);
        }));
        if ($steps === []) {
            return [];
        }
        $workflow = $this->graph->workflow($workflowId);
        $errors = [];
        foreach ($steps as $node) {
            $error = $this->configError(is_array($node['config']) ? $node['config'] : [], $workflow);
            if ($error !== null) {
                $errors[] = "Create issue step '{$node['name']}': {$error}";
            }
        }

        return $errors;
    }

    /**
     * The problem with a create_issue step's literal project and type settings, or null. Settings given as
     * expressions are checked when the step runs.
     *
     * @param  array      $config
     * @param  array|null $workflow As WorkflowGraphReader::workflow returns it
     * @return string|null
     */
    public function configError(array $config, ?array $workflow): ?string
    {
        $projectId = self::setting($config, 'projectId');
        if ($projectId === null) {
            return $workflow !== null && WorkflowKind::isIntegrationFlow($workflow['kind'] ?? null)
                ? self::PROJECT_REQUIRED
                : null;
        }
        if (NodeKindCatalog::isExpression($projectId)) {
            return null;
        }
        if (!is_string($projectId) || trim($projectId) === '') {
            return 'config.projectId names no project.';
        }
        $projectId = trim($projectId);
        $error = $this->projectError($projectId, $workflow['workspaceId'] ?? null);
        if ($error !== null) {
            return $error;
        }
        $typeId = self::setting($config, 'typeId');
        if ($typeId === null || NodeKindCatalog::isExpression($typeId)) {
            return null;
        }
        if (!is_string($typeId) || trim($typeId) === '') {
            return 'config.typeId names no issue type.';
        }

        return $this->typeError(trim($typeId), $projectId);
    }

    /**
     * The problem with creating an issue in the project from a workflow of the workspace, or null.
     *
     * @param  string      $projectId
     * @param  string|null $workspaceId The workflow's workspace; null skips the check
     * @return string|null
     */
    public function projectError(string $projectId, ?string $workspaceId): ?string
    {
        $project = $this->records->project($projectId);
        if ($project === null) {
            return "config.projectId names project {$projectId}, which does not exist.";
        }
        if ($workspaceId !== null && $workspaceId !== '' && $project['workspaceId'] !== $workspaceId) {
            return "config.projectId names project {$projectId}, which is not in the workflow's workspace.";
        }

        return null;
    }

    /**
     * The problem with giving an issue of the project the type, or null.
     *
     * @param  string $typeId
     * @param  string $projectId
     * @return string|null
     */
    public function typeError(string $typeId, string $projectId): ?string
    {
        return $this->records->issueTypeInProject($typeId, $projectId)
            ? null
            : "config.typeId names issue type {$typeId}, which is not a type of project {$projectId}.";
    }

    /**
     * A setting's value, null when it is unset or blank.
     *
     * @param  array  $config
     * @param  string $name
     * @return mixed
     */
    private static function setting(array $config, string $name)
    {
        $value = $config[$name] ?? null;

        return $value === null || (is_string($value) && trim($value) === '') ? null : $value;
    }
}
