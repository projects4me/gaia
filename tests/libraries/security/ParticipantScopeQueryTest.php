<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\ParticipantScope;
use PHPUnit\Framework\TestCase;

/**
 * The participant predicate (RBAC D-083) compiles and runs as PHQL, in a
 * WHERE and in a join condition, against the real model metadata.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Security
 * @category Test
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParticipantScopeQueryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\Di::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }
    }

    /**
     * @return ParticipantScope
     */
    private function scope()
    {
        $metaManager = \Phalcon\Di\Di::getDefault()->get('metaManager');
        return new ParticipantScope(function ($model) use ($metaManager) {
            return $metaManager->getModelMeta($model);
        });
    }

    public static function provideModels()
    {
        return [
            ['Conversationroom'],
            ['Comment'],
            ['Vote'],
            ['Tagged'],
            ['Activity'],
            ['Conversationroomcount'],
            ['Conversationparticipant'],
        ];
    }

    /**
     * @dataProvider provideModels
     */
    public function testPredicateRunsInAWhere($model)
    {
        $scope = $this->scope();
        $where = $scope->visibleWhere($model, $model);
        $this->assertNotNull($where);

        $rows = \Phalcon\Di\Di::getDefault()->get('modelsManager')->createBuilder()
            ->columns(["COUNT({$model}.id) AS total"])
            ->from([$model => 'Gaia\\MVC\\Models\\' . $model])
            ->where($where, $scope->bind('no-such-user'))
            ->getQuery()
            ->execute();

        $this->assertGreaterThanOrEqual(0, (int) $rows->getFirst()->total);
    }

    public function testPredicateRunsInAJoinCondition()
    {
        $scope = $this->scope();
        $where = $scope->visibleWhere('Conversationroom', 'conversations');

        $builder = \Phalcon\Di\Di::getDefault()->get('modelsManager')->createBuilder()
            ->columns(['Project.id', 'conversations.id AS roomId'])
            ->from(['Project' => 'Gaia\\MVC\\Models\\Project'])
            ->leftJoin(
                'Gaia\\MVC\\Models\\Conversationroom',
                'Project.id = conversations.projectId AND (' . $where . ')',
                'conversations'
            )
            ->where('Project.id = :projectId:', ['projectId' => 'no-such-project']);
        $builder->setBindParams($scope->bind('no-such-user'), true);

        $this->assertCount(0, $builder->getQuery()->execute());
    }
}
