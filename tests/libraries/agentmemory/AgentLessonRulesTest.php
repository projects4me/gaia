<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\AgentMemory;

use Gaia\Exception\Access;
use Gaia\Libraries\AgentMemory\AgentLessonRules;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentLessonRules (Agent memory contract 1.2): only the agent's user proposes a candidate, a lesson
 * has a kind, at most 300 characters of text and evidence, and people may only edit or retire it.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentLessonRulesTest extends TestCase
{
    /**
     * @return void
     */
    public function testANewLessonIsACandidateInTheAgentsWorkspace()
    {
        $lesson = $this->lesson(['workspaceId' => 'forged']);

        $this->assertNull($this->rules()->checkCreate($lesson, 'user-1'));
        $this->assertSame('ws-1', $lesson->workspaceId);
        $this->assertSame('candidate', $lesson->status);
        $this->assertSame(0, $lesson->weight);
    }

    /**
     * @return void
     */
    public function testAnotherWriterIsRefusedAndTheSystemIsNotChecked()
    {
        $this->assertNull($this->rules()->checkCreate($this->lesson(), null));
        $this->expectException(Access::class);
        $this->rules()->checkCreate($this->lesson(), 'person-1');
    }

    /**
     * @return void
     */
    public function testANewLessonCannotArriveActiveWeightedOrMerged()
    {
        foreach ([['status' => 'active'], ['weight' => 2], ['mergedInto' => 'l-2']] as $attributes) {
            $this->assertSame(array_keys($attributes)[0], $this->rules()->checkCreate($this->lesson($attributes), 'user-1')[0]);
        }
    }

    /**
     * @return void
     */
    public function testKindTextAndEvidenceAreChecked()
    {
        $this->assertSame('agentId', $this->rules(false)->checkCreate($this->lesson(), 'user-1')[0]);
        $this->assertSame('kind', $this->rules()->checkCreate($this->lesson(['kind' => 'idea']), 'user-1')[0]);
        $this->assertSame('text', $this->rules()->checkCreate($this->lesson(['text' => '  ']), 'user-1')[0]);
        $this->assertSame('text', $this->rules()->checkCreate($this->lesson(['text' => str_repeat('a', 301)]), 'user-1')[0]);
        $this->assertNull($this->rules()->checkCreate($this->lesson(['text' => str_repeat('a', 300)]), 'user-1'));
        foreach (['', 'nope', '[]', '{}', '{"type":"issue","id":"1"}', '[{"type":"doc","id":"1"}]', '[{"type":"idea"}]', '[{"type":"idea","id":""}]'] as $evidence) {
            $this->assertSame('evidence', $this->rules()->checkCreate($this->lesson(['evidence' => $evidence]), 'user-1')[0], $evidence);
        }
        $this->assertNull($this->rules()->checkCreate($this->lesson(['evidence' => '[{"type":"idea","id":"i-1"},{"type":"issue","id":"i-2"}]']), 'user-1'));
    }

    /**
     * @return void
     */
    public function testPeopleEditAndRetireButDoNotActivateOrReweigh()
    {
        $this->assertNull($this->rules()->checkUpdate($this->lesson(['text' => 'Better']), $this->snapshot(), 'person-1'));
        $this->assertNull($this->rules()->checkUpdate($this->lesson(['status' => 'retired']), $this->snapshot(), 'person-1'));
        $this->assertSame('status', $this->rules()->checkUpdate($this->lesson(['status' => 'active']), $this->snapshot(), 'person-1')[0]);
        $this->assertSame('weight', $this->rules()->checkUpdate($this->lesson(['weight' => 5]), $this->snapshot(), 'person-1')[0]);
        $this->assertSame('mergedInto', $this->rules()->checkUpdate($this->lesson(['mergedInto' => 'l-2', 'status' => 'retired']), $this->snapshot(), 'person-1')[0]);
    }

    /**
     * @return void
     */
    public function testTheAgentAndTheSystemMoveALessonThroughItsStatuses()
    {
        $this->assertNull($this->rules()->checkUpdate($this->lesson(['status' => 'active', 'weight' => 1]), $this->snapshot(), 'user-1'));
        $this->assertNull($this->rules()->checkUpdate($this->lesson(['status' => 'retired', 'mergedInto' => 'l-2']), $this->snapshot(), null));
        $this->assertSame('status', $this->rules()->checkUpdate($this->lesson(['status' => 'gone']), $this->snapshot(), 'user-1')[0]);
    }

    /**
     * @return void
     */
    public function testAMergeNeedsARetiredLessonAndAnotherLiveLessonOfTheAgent()
    {
        $merge = ['mergedInto' => 'l-2'];
        $this->assertSame('mergedInto', $this->rules()->checkUpdate($this->lesson($merge), $this->snapshot(), 'user-1')[0]);
        $this->assertSame('mergedInto', $this->rules()->checkUpdate($this->lesson(['status' => 'retired', 'mergedInto' => 'lesson-1']), $this->snapshot(), 'user-1')[0]);
        $this->assertSame('mergedInto', $this->rules(true, false)->checkUpdate($this->lesson(['status' => 'retired'] + $merge), $this->snapshot(), 'user-1')[0]);
    }

    /**
     * @return void
     */
    public function testTheAgentOfALessonCannotMove()
    {
        foreach (['agentId' => 'agent-2', 'workspaceId' => 'ws-2'] as $field => $value) {
            $this->assertSame($field, $this->rules()->checkUpdate($this->lesson([$field => $value]), $this->snapshot(), 'user-1')[0]);
        }
    }

    /**
     * @param  array $attributes
     * @return \stdClass
     */
    private function lesson(array $attributes = [])
    {
        $lesson = new \stdClass();
        foreach (array_merge([
            'id' => 'lesson-1',
            'agentId' => 'agent-1',
            'workspaceId' => 'ws-1',
            'kind' => 'practice',
            'text' => 'Run the changed tests first.',
            'evidence' => '[{"type":"issue","id":"i-1"}]',
            'status' => 'candidate',
            'weight' => 0,
            'mergedInto' => null,
        ], $attributes) as $field => $value) {
            $lesson->$field = $value;
        }

        return $lesson;
    }

    /**
     * @return array
     */
    private function snapshot()
    {
        return ['agentId' => 'agent-1', 'workspaceId' => 'ws-1', 'status' => 'candidate', 'weight' => 0, 'mergedInto' => null];
    }

    /**
     * @param  bool $agentExists
     * @param  bool $mergeTargetExists
     * @return AgentLessonRules
     */
    private function rules($agentExists = true, $mergeTargetExists = true)
    {
        return new class ($agentExists, $mergeTargetExists) extends AgentLessonRules {
            private $agentExists;
            private $targetExists;

            public function __construct($agentExists, $targetExists)
            {
                $this->agentExists = $agentExists;
                $this->targetExists = $targetExists;
            }

            protected function findAgent($agentId)
            {
                if (!$this->agentExists) {
                    return null;
                }
                $agent = new \stdClass();
                $agent->userId = 'user-1';
                $agent->workspaceId = 'ws-1';

                return $agent;
            }

            protected function lessonExists($id, $agentId)
            {
                return $this->targetExists;
            }
        };
    }
}
