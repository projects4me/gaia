<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ActionCatalog;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\ProjectMembers;
use Gaia\Libraries\Workflows\UserSelector;
use Gaia\Libraries\Workflows\WorkflowRecords;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Test support: the workflow actions over a fake record store with one project, `project-jira` (short code jira,
 * default type type-task, in the workspace given) whose only member is the user given (`user-service` by default).
 * A created record gets a fresh GUID; `writes` lists [model, values, user] of each create.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueCreatingActions
{
    /**
     * @var WorkflowRecords The fake store; its public `writes` lists the creates.
     */
    public $records;

    /**
     * @var ActionCatalog
     */
    public $actions;

    /**
     * @param string $workspaceId The project's workspace.
     * @param string $memberId    The project's only member.
     */
    public function __construct($workspaceId, $memberId = 'user-service')
    {
        $this->records = new class ($workspaceId) extends WorkflowRecords {
            public $writes = [];
            private $workspaceId;

            public function __construct($workspaceId)
            {
                $this->workspaceId = $workspaceId;
            }

            public function find($model, $id)
            {
                return null;
            }

            public function create($model, array $values, $userId)
            {
                $this->writes[] = [$model, $values, $userId];

                return new class ($model, ['id' => create_guid()] + $values) {
                    public $model;
                    private $values;

                    public function __construct($model, array $values)
                    {
                        $this->model = $model;
                        $this->values = $values;
                    }

                    public function readAttribute($field)
                    {
                        return $this->values[$field] ?? null;
                    }
                };
            }

            public function modelName($record)
            {
                return $record->model;
            }

            public function project($projectId)
            {
                return $projectId === 'project-jira' ? ['shortCode' => 'jira', 'workspaceId' => $this->workspaceId] : null;
            }

            public function issueTypeInProject($typeId, $projectId)
            {
                return $typeId === 'type-task' && $projectId === 'project-jira';
            }

            public function defaultIssueTypeId($projectId)
            {
                return $projectId === 'project-jira' ? 'type-task' : null;
            }
        };
        $users = new UserSelector(new class ($memberId) extends ProjectMembers {
            private $memberId;

            public function __construct($memberId)
            {
                $this->memberId = $memberId;
            }

            public function isMember($projectId, $userId)
            {
                return $projectId === 'project-jira' && $userId === $this->memberId;
            }

            public function firstWithRole($projectId, $role)
            {
                return null;
            }

            public function sponsorOf($userId)
            {
                return null;
            }
        });
        $this->actions = new ActionCatalog($this->records, $users, new ExpressionResolver($users->functions()));
    }
}
