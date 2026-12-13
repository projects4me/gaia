<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\AgentMemory;

use Gaia\Exception\Access;
use Gaia\Exception\Conflict;
use Gaia\Libraries\AgentMemory\AgentStateRules;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentStateRules (Agent memory contract 1.1): only the agent's user writes, one live row per subject,
 * a JSON body of at most 8,000 characters and a version that must be the stored one.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentStateRulesTest extends TestCase
{
    /**
     * @return void
     */
    public function testANewStateTakesTheAgentsWorkspaceAndVersionOne()
    {
        $state = $this->state(['version' => 7, 'workspaceId' => 'forged']);

        $this->assertNull($this->rules()->checkCreate($state, 'user-1'));
        $this->assertSame('ws-1', $state->workspaceId);
        $this->assertSame(1, $state->version);
    }

    /**
     * @return void
     */
    public function testAnotherWriterIsRefused()
    {
        $this->expectException(Access::class);
        $this->rules()->checkCreate($this->state(), 'someone-else');
    }

    /**
     * @return void
     */
    public function testTheSystemIsNotChecked()
    {
        $this->assertNull($this->rules()->checkCreate($this->state(), null));
    }

    /**
     * @return void
     */
    public function testAnUnknownAgentSubjectTypeAndMissingSubjectAreInvalid()
    {
        $this->assertSame('agentId', $this->rules(false)->checkCreate($this->state(), 'user-1')[0]);
        $this->assertSame('subjectType', $this->rules()->checkCreate($this->state(['subjectType' => 'doc']), 'user-1')[0]);
        $this->assertSame('subjectId', $this->rules()->checkCreate($this->state(['subjectId' => '']), 'user-1')[0]);
    }

    /**
     * @return void
     */
    public function testABodyMustBeAJsonObjectOfAtMostEightThousandCharacters()
    {
        $this->assertNull($this->rules()->checkCreate($this->state(['body' => '{"status":"ok"}']), 'user-1'));
        $this->assertNull($this->rules()->checkCreate($this->state(['body' => '{"0":1}']), 'user-1'));
        $this->assertNull($this->rules()->checkCreate($this->state(['body' => null]), 'user-1'));
        foreach (['not json', '[]', '[1,2]', 'null', '5', '"text"', '{"x":"' . str_repeat('a', 8000) . '"}'] as $body) {
            $this->assertSame('body', $this->rules()->checkCreate($this->state(['body' => $body]), 'user-1')[0], $body);
        }
    }

    /**
     * @return void
     */
    public function testASecondLiveRowForTheSameSubjectIsAConflict()
    {
        $this->expectException(Conflict::class);
        $this->rules(true, true)->checkCreate($this->state(), 'user-1');
    }

    /**
     * @return void
     */
    public function testAnUpdateNamingTheStoredVersionRaisesIt()
    {
        $state = $this->state(['version' => 3, 'workspaceId' => 'ws-1']);

        $this->assertNull($this->rules()->checkUpdate($state, $this->snapshot(3), 'user-1'));
        $this->assertSame(4, $state->version);
    }

    /**
     * @return void
     */
    public function testAnUpdateNamingAnOlderVersionIsAConflict()
    {
        $this->expectException(Conflict::class);
        $this->rules()->checkUpdate($this->state(['version' => 2, 'workspaceId' => 'ws-1']), $this->snapshot(3), 'user-1');
    }

    /**
     * @return void
     */
    public function testAnUpdateByAnotherWriterIsRefused()
    {
        $this->expectException(Access::class);
        $this->rules()->checkUpdate($this->state(['version' => 3, 'workspaceId' => 'ws-1']), $this->snapshot(3), 'person-1');
    }

    /**
     * @return void
     */
    public function testTheKeyOfAnExistingStateCannotMove()
    {
        foreach (['agentId' => 'agent-2', 'subjectType' => 'idea', 'subjectId' => 's-2', 'workspaceId' => 'ws-2'] as $field => $value) {
            $state = $this->state(['version' => 3, 'workspaceId' => 'ws-1', $field => $value]);
            $this->assertSame($field, $this->rules()->checkUpdate($state, $this->snapshot(3), 'user-1')[0], $field);
        }
    }

    /**
     * A field left out of the request is never set on the model; reading it must not raise a notice.
     *
     * @return void
     */
    public function testAFieldMissingFromTheRequestIsInvalidWithoutANotice()
    {
        $state = new \stdClass();
        $state->agentId = 'agent-1';

        $notices = [];
        set_error_handler(function ($errno, $errstr) use (&$notices) {
            $notices[] = $errstr;
            return true;
        });
        try {
            $this->assertSame('subjectType', $this->rules()->checkCreate($state, 'user-1')[0]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $notices);
    }

    /**
     * @param  array $attributes
     * @return \stdClass
     */
    private function state(array $attributes = [])
    {
        $state = new \stdClass();
        foreach (array_merge([
            'id' => 'state-1',
            'agentId' => 'agent-1',
            'subjectType' => 'issue',
            'subjectId' => 'issue-1',
            'body' => '{"status":"x"}',
        ], $attributes) as $field => $value) {
            $state->$field = $value;
        }

        return $state;
    }

    /**
     * @param  int $version
     * @return array
     */
    private function snapshot($version)
    {
        return ['agentId' => 'agent-1', 'subjectType' => 'issue', 'subjectId' => 'issue-1', 'workspaceId' => 'ws-1', 'version' => $version];
    }

    /**
     * @param  bool $agentExists
     * @param  bool $taken
     * @return AgentStateRules
     */
    private function rules($agentExists = true, $taken = false)
    {
        return new class ($agentExists, $taken) extends AgentStateRules {
            private $agentExists;
            private $taken;

            public function __construct($agentExists, $taken)
            {
                $this->agentExists = $agentExists;
                $this->taken = $taken;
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

            protected function subjectTaken($state)
            {
                return $this->taken;
            }
        };
    }
}
