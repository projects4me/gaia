<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\MVC\Models\Issuestatus;
use Gaia\MVC\Models\Issuetype;
use Gaia\MVC\Models\Project;
use Gaia\MVC\Models\User;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Reads and writes the records workflow actions work on. A write is made
 * as a given user, so the record's createdUser / modifiedUser (set by the
 * model behaviours from the current user) is that user and not whoever
 * caused the event.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowRecords
{
    /** The name of the issue type a create_issue step uses when none is given (Workflows D-022). */
    private const DEFAULT_ISSUE_TYPE = 'Task';

    /**
     * A live record of a model, by id.
     *
     * @param  string $model The model name, such as Issue.
     * @param  string $id
     * @return \Phalcon\Mvc\ModelInterface|null
     */
    public function find($model, $id)
    {
        $class = self::modelClass($model);
        // `deleted` is a boolean on some tables and a smallint on others (issues), so it is
        // checked here rather than compared in the query.
        $record = $class::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => (string) $id],
        ]);

        return $record && !$record->readAttribute('deleted') ? $record : null;
    }

    /**
     * Creates a record as the user. It always gets a new GUID id; an id in the values is ignored.
     *
     * @param  string $model
     * @param  array  $values
     * @param  string $userId
     * @return \Phalcon\Mvc\ModelInterface
     * @throws WorkflowStepException When the record does not validate.
     */
    public function create($model, array $values, $userId)
    {
        $class = self::modelClass($model);
        $record = new $class();
        unset($values['id']);
        $record->writeAttribute('id', create_guid());
        foreach ($values as $field => $value) {
            $record->writeAttribute($field, $value);
        }

        return $this->saveAs($record, $userId, "create the {$model}");
    }

    /**
     * Changes fields of a record as the user. Afterwards `$record->audit`
     * holds what changed.
     *
     * @param  \Phalcon\Mvc\ModelInterface $record
     * @param  array                       $values
     * @param  string                      $userId
     * @return \Phalcon\Mvc\ModelInterface
     * @throws WorkflowStepException When the record does not validate.
     */
    public function update($record, array $values, $userId)
    {
        foreach ($values as $field => $value) {
            $record->writeAttribute($field, $value);
        }

        return $this->saveAs($record, $userId, 'update the ' . $this->modelName($record));
    }

    /**
     * The model name of a record, such as Issue.
     *
     * @param  \Phalcon\Mvc\ModelInterface $record
     * @return string
     */
    public function modelName($record)
    {
        return (new \ReflectionClass($record))->getShortName();
    }

    /**
     * A model's fields, name => editor type (see ModelFieldTypes).
     *
     * @param  string $model
     * @return array
     */
    public function fields($model)
    {
        return (new ModelFieldTypes())->forModel($model);
    }

    /**
     * A model's secure fields (see ModelFieldTypes::secure).
     *
     * @param  string $model
     * @return string[]
     */
    public function secureFields($model)
    {
        return (new ModelFieldTypes())->secure($model);
    }

    /**
     * The issue status with this id or name: the project's own status, else the system status
     * (the system statuses belong to no project).
     *
     * @param  string $projectId
     * @param  string $status
     * @return array|null {id, name}
     */
    public function issueStatus($projectId, $status)
    {
        $conditions = '(id = :status: OR name = :status:) AND deleted = false AND ';
        $row = Issuestatus::findFirst([
            'conditions' => $conditions . 'projectId = :projectId:',
            'bind' => ['projectId' => (string) $projectId, 'status' => (string) $status],
        ]);
        if (!$row) {
            $row = Issuestatus::findFirst([
                'conditions' => $conditions . "(projectId IS NULL OR projectId = '')",
                'bind' => ['status' => (string) $status],
            ]);
        }

        return $row ? ['id' => (string) $row->id, 'name' => (string) $row->name] : null;
    }

    /**
     * A live project's short code and workspace.
     *
     * @param  string $projectId
     * @return array|null {shortCode: string, workspaceId: ?string}
     */
    public function project($projectId)
    {
        // projects.deleted is a smallint column (see LiveRecords).
        $project = Project::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => (string) $projectId],
        ]);
        if (!$project) {
            return null;
        }
        $workspaceId = (string) $project->workspaceId;

        return ['shortCode' => (string) $project->shortCode, 'workspaceId' => $workspaceId === '' ? null : $workspaceId];
    }

    /**
     * Whether a live issue type can be used in the project: one of the project's own or a shared one (no project).
     *
     * @param  string $typeId
     * @param  string $projectId
     * @return bool
     */
    public function issueTypeInProject($typeId, $projectId)
    {
        // issue_types.deleted is a smallint column.
        return (bool) Issuetype::findFirst([
            'conditions' => "id = :id: AND deleted = 0 AND (projectId = :projectId: OR projectId IS NULL OR projectId = '')",
            'bind' => ['id' => (string) $typeId, 'projectId' => (string) $projectId],
        ]);
    }

    /**
     * The project's default issue type: its own Task type, else a shared one (Workflows D-022).
     *
     * @param  string $projectId
     * @return string|null
     */
    public function defaultIssueTypeId($projectId)
    {
        $type = Issuetype::findFirst([
            'conditions' => 'name = :name: AND projectId = :projectId: AND deleted = 0',
            'bind' => ['name' => self::DEFAULT_ISSUE_TYPE, 'projectId' => (string) $projectId],
        ]) ?: Issuetype::findFirst([
            'conditions' => "name = :name: AND (projectId IS NULL OR projectId = '') AND deleted = 0",
            'bind' => ['name' => self::DEFAULT_ISSUE_TYPE],
            'order' => 'system DESC, id ASC',
        ]);

        return $type ? (string) $type->id : null;
    }

    /**
     * The model class of a model name or record key (`issue` → Issue).
     *
     * @param  string $model
     * @return string
     * @throws WorkflowStepException When there is no such model.
     */
    public static function modelClass($model)
    {
        $class = '\\Gaia\\MVC\\Models\\' . ucfirst(strtolower((string) $model));
        if (!preg_match('/^[a-z]+$/i', (string) $model) || !class_exists($class)) {
            throw new WorkflowStepException("There is no {$model} model.");
        }

        return $class;
    }

    /**
     * @param  \Phalcon\Mvc\ModelInterface $record
     * @param  string                      $userId
     * @param  string                      $what
     * @return \Phalcon\Mvc\ModelInterface
     * @throws WorkflowStepException
     */
    private function saveAs($record, $userId, $what)
    {
        global $currentUser;

        $user = User::findFirst(['conditions' => 'id = :id:', 'bind' => ['id' => (string) $userId]]);
        if (!$user) {
            throw new WorkflowStepException("User {$userId} does not exist.");
        }

        $previous = $currentUser;
        $currentUser = $user;
        try {
            $saved = $record->save();
        } finally {
            $currentUser = $previous;
        }

        if (!$saved) {
            $messages = array_map(function ($message) {
                return $message->getMessage();
            }, $record->getMessages());
            throw new WorkflowStepException("Could not {$what}: " . implode(' ', $messages));
        }

        return $record;
    }
}
