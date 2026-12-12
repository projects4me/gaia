<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use PHPUnit\Framework\TestCase;

/**
 * Pure-helper coverage for Project membership record-scope builders.
 *
 * Loads Project.php directly so these assertions run without Phalcon model bootstrap.
 * Skips if Gaia\Core\MVC\Models\Model is unavailable.
 */
class ProjectAclScopeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!class_exists('Gaia\\Core\\MVC\\Models\\Model', false)
            && !class_exists('Gaia\\Core\\MVC\\Models\\Model', true)
        ) {
            return;
        }

        if (!class_exists('Gaia\\MVC\\Models\\Project', false)) {
            $path = dirname(__DIR__, 3) . '/app/models/Project.php';
            if (defined('APP_PATH')) {
                $path = APP_PATH . '/app/models/Project.php';
            }
            require_once $path;
        }
    }

    protected function setUp(): void
    {
        if (!class_exists('Gaia\\MVC\\Models\\Project', false)
            && !class_exists('Gaia\\MVC\\Models\\Project', true)
        ) {
            $this->markTestSkipped('Project model could not be loaded without Phalcon');
        }
    }

    public function testNormalizeGroupKeyBindingAcceptsFieldOrPaths()
    {
        $this->assertSame(
            ['field' => 'projectId'],
            \Gaia\MVC\Models\Project::normalizeGroupKeyBinding(null)
        );
        $this->assertSame(
            ['field' => 'projectId'],
            \Gaia\MVC\Models\Project::normalizeGroupKeyBinding('projectId')
        );
        $paths = ['paths' => [['relatedModel' => 'Issue']]];
        $this->assertSame(
            $paths,
            \Gaia\MVC\Models\Project::normalizeGroupKeyBinding($paths)
        );
    }

    public function testSelfBindingUsesId()
    {
        $this->assertSame(
            ['field' => 'id'],
            \Gaia\MVC\Models\Project::selfBinding()
        );
    }

    public function testBuildAclWhereForDirectField()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'Issue',
            ['field' => 'projectId'],
            ['proj-a', 'proj-b']
        );
        $this->assertSame(
            "Issue.projectId IN ('proj-a','proj-b')",
            $where
        );
    }

    public function testBuildAclWhereEmptyIdsDeniesAll()
    {
        $this->assertSame(
            '1 = 0',
            \Gaia\MVC\Models\Project::buildAclWhere('Project', ['field' => 'id'], [])
        );
    }

    /**
     * RBAC D-087: every alsoFields project must be in scope too.
     */
    public function testBuildAclWhereRequiresAlsoFieldsInScope()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'outgoingLinks',
            ['field' => 'projectId', 'alsoFields' => ['targetProjectId']],
            ['proj-a']
        );
        $this->assertSame(
            "outgoingLinks.projectId IN ('proj-a') AND outgoingLinks.targetProjectId IN ('proj-a')",
            $where
        );
    }

    public function testAlsoScopeFieldsDefaultsToNone()
    {
        $this->assertSame([], \Gaia\MVC\Models\Project::alsoScopeFields(['field' => 'projectId']));
        $this->assertSame(
            ['targetProjectId'],
            \Gaia\MVC\Models\Project::alsoScopeFields(['field' => 'projectId', 'alsoFields' => ['targetProjectId']])
        );
    }

    public function testAlsoScopeFieldsRejectsAnythingButAFieldName()
    {
        $this->expectException(\InvalidArgumentException::class);
        \Gaia\MVC\Models\Project::alsoScopeFields(['field' => 'projectId', 'alsoFields' => ['x) OR (1 = 1']]);
    }

    public function testBuildAclWhereForPaths()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'Comment',
            [
                'paths' => [
                    [
                        'when' => ['relatedTo' => 'issues'],
                        'relatedModel' => 'Issue',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                ],
            ],
            ['proj-a']
        );

        $this->assertStringContainsString("Comment.relatedTo = 'issues'", $where);
        $this->assertStringContainsString(
            'SELECT Issue.id FROM [Gaia\\MVC\\Models\\Issue] AS Issue',
            $where
        );
        $this->assertStringContainsString("Issue.projectId IN ('proj-a')", $where);
    }

    /**
     * A workspace activity is visible through the projects of the workspace
     * (Workspaces D-019): relatedId is matched against Project.workspaceId.
     */
    public function testBuildAclWhereForWorkspacePathGoesThroughProjects()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'Activity',
            [
                'paths' => [
                    [
                        'when' => ['relatedTo' => 'workspace'],
                        'relatedModel' => 'Project',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'workspaceId',
                        'projectField' => 'id',
                    ],
                ],
            ],
            ['proj-a']
        );

        $this->assertSame(
            "((Activity.relatedTo = 'workspace' AND Activity.relatedId IN ("
            . 'SELECT Project.workspaceId FROM [Gaia\\MVC\\Models\\Project] AS Project '
            . "WHERE Project.id IN ('proj-a'))))",
            $where
        );
    }

    public function testBuildAclWhereForPathsSkipsRedundantSelfSubquery()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'Activity',
            [
                'paths' => [
                    [
                        'when' => ['relatedTo' => 'project'],
                        'relatedModel' => 'Project',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'id',
                    ],
                    [
                        'when' => ['relatedTo' => 'issue'],
                        'relatedModel' => 'Issue',
                        'localKey' => 'relatedId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                ],
            ],
            ['proj-a']
        );

        $this->assertStringContainsString(
            "(Activity.relatedTo = 'project' AND Activity.relatedId IN ('proj-a'))",
            $where
        );
        $this->assertStringNotContainsString('FROM Project', $where);
        $this->assertStringContainsString(
            'SELECT Issue.id FROM [Gaia\\MVC\\Models\\Issue] AS Issue',
            $where
        );
    }

    public function testBuildAclWhereForPathWithoutWhenAppliesToEveryRow()
    {
        $where = \Gaia\MVC\Models\Project::buildAclWhere(
            'Ideamessage',
            $this->ideaPathBinding(),
            ['proj-a']
        );

        $this->assertSame(
            "((1 = 1 AND Ideamessage.ideaId IN (SELECT Idea.id FROM [Gaia\\MVC\\Models\\Idea] AS Idea "
            . "WHERE Idea.projectId IN ('proj-a'))))",
            $where
        );
    }

    public function testResolveProjectIdForAttributesSkipsFieldBindings()
    {
        $this->assertFalse(
            \Gaia\MVC\Models\Project::resolveProjectIdForAttributes(
                ['field' => 'projectId'],
                ['projectId' => 'proj-a']
            )
        );
    }

    public function testResolveProjectIdForAttributesSkipsPayloadWithoutParent()
    {
        $this->assertFalse(
            \Gaia\MVC\Models\Project::resolveProjectIdForAttributes(
                $this->ideaPathBinding(),
                ['body' => 'Edited message']
            )
        );
    }

    public function testResolveProjectIdForAttributesSkipsPathsWhoseWhenDoesNotMatch()
    {
        $binding = [
            'paths' => [
                [
                    'when' => ['relatedTo' => 'issues'],
                    'relatedModel' => 'Issue',
                    'localKey' => 'relatedId',
                    'relatedKey' => 'id',
                    'projectField' => 'projectId',
                ],
            ],
        ];

        $this->assertFalse(
            \Gaia\MVC\Models\Project::resolveProjectIdForAttributes(
                $binding,
                ['relatedTo' => 'wikis', 'relatedId' => 'wiki-1']
            )
        );
    }

    /**
     * Binding of a model that reaches its project through its idea.
     *
     * @return array
     */
    private function ideaPathBinding()
    {
        return [
            'paths' => [
                [
                    'relatedModel' => 'Idea',
                    'localKey' => 'ideaId',
                    'relatedKey' => 'id',
                    'projectField' => 'projectId',
                ],
            ],
        ];
    }
}
