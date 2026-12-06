<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocassistRunPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DocassistRunPolicy: who may start each kind of run in each doc AI mode, and whom it is for.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistRunPolicyTest extends TestCase
{
    const AGENT_USER = 'agent-user-1';

    /**
     * @return array
     */
    public static function proactiveModes()
    {
        return [
            'mine' => ['mine'],
            'everywhere' => ['everywhere'],
        ];
    }

    /**
     * @dataProvider proactiveModes
     * @param  string $mode
     * @return void
     */
    public function testTheAgentLogsAProactiveRunForTheTriggeringPerson($mode)
    {
        $decision = $this->policy()->decide('proactive', $mode, self::AGENT_USER, self::AGENT_USER, 'user-2', 'project-1', 'doc-1');

        $this->assertSame(['requestedBy' => 'user-2'], $decision);
    }

    /**
     * @return array
     */
    public static function nonProactiveModes()
    {
        return [
            'off' => ['off'],
            'asked' => ['asked'],
        ];
    }

    /**
     * @dataProvider nonProactiveModes
     * @param  string $mode
     * @return void
     */
    public function testProactiveIsRefusedWhenTheModeDoesNotAllowIt($mode)
    {
        $decision = $this->policy()->decide('proactive', $mode, self::AGENT_USER, self::AGENT_USER, 'user-2', 'project-1', 'doc-1');

        $this->assertRefused('docId', 'ai_mode:', $decision);
    }

    /**
     * @return void
     */
    public function testAPersonCannotLogAProactiveRun()
    {
        $decision = $this->policy()->decide('proactive', 'everywhere', 'user-1', self::AGENT_USER, 'user-1', 'project-1', 'doc-1');

        $this->assertRefused('kind', 'acting agent', $decision);
    }

    /**
     * @return void
     */
    public function testTheAgentCannotAskOrReview()
    {
        foreach (['ask', 'review'] as $kind) {
            $decision = $this->policy()->decide($kind, 'everywhere', self::AGENT_USER, self::AGENT_USER, null, 'project-1', 'doc-1');

            $this->assertRefused('kind', 'acting agent', $decision);
        }
    }

    /**
     * @return void
     */
    public function testAPersonsAskIsForTheCallerWhateverThePayloadSays()
    {
        foreach (['asked', 'mine', 'everywhere'] as $mode) {
            $decision = $this->policy()->decide('ask', $mode, 'user-1', self::AGENT_USER, 'someone', 'project-1', 'doc-1');

            $this->assertSame(['requestedBy' => 'user-1'], $decision);
        }
    }

    /**
     * @return void
     */
    public function testAskAndReviewAreRefusedWhenTheModeIsOff()
    {
        foreach (['ask', 'review'] as $kind) {
            $decision = $this->policy()->decide($kind, 'off', 'user-1', self::AGENT_USER, null, 'project-1', 'doc-1');

            $this->assertRefused('docId', 'ai_mode_off', $decision);
        }
    }

    /**
     * @return void
     */
    public function testAskAndReviewAreRefusedWhenTheModeIsUnknown()
    {
        foreach (['ask', 'review'] as $kind) {
            $decision = $this->policy()->decide($kind, 'Off', 'user-1', self::AGENT_USER, null, 'project-1', 'doc-1');

            $this->assertRefused('docId', 'ai_mode_off', $decision);
        }
    }

    /**
     * @return void
     */
    public function testAnOptedOutTriggerIsRefused()
    {
        $decision = $this->policy(true, true)->decide('proactive', 'mine', self::AGENT_USER, self::AGENT_USER, 'user-2', 'project-1', 'doc-1');

        $this->assertRefused('requestedBy', 'opted_out', $decision);
    }

    /**
     * @return void
     */
    public function testATriggerOutsideTheProjectIsRefused()
    {
        $decision = $this->policy(false)->decide('proactive', 'mine', self::AGENT_USER, self::AGENT_USER, 'user-9', 'project-1', 'doc-1');

        $this->assertRefused('requestedBy', 'member', $decision);
    }

    /**
     * @return void
     */
    public function testAProactiveRunNeedsItsTrigger()
    {
        foreach ([null, '', 5] as $requestedBy) {
            $decision = $this->policy()->decide('proactive', 'mine', self::AGENT_USER, self::AGENT_USER, $requestedBy, 'project-1', 'doc-1');

            $this->assertRefused('requestedBy', 'required', $decision);
        }
    }

    /**
     * @return void
     */
    public function testADocWithoutAModeIsAsked()
    {
        $this->assertSame('asked', DocassistRunPolicy::modeOf(null));
        $this->assertSame('asked', DocassistRunPolicy::modeOf(''));
        $this->assertSame('mine', DocassistRunPolicy::modeOf('mine'));
    }

    /**
     * @param  string $field
     * @param  string $text
     * @param  array  $decision
     * @return void
     */
    private function assertRefused($field, $text, array $decision)
    {
        $this->assertArrayNotHasKey('requestedBy', $decision);
        $this->assertSame($field, $decision['field']);
        $this->assertStringContainsString($text, $decision['message']);
    }

    /**
     * @param  bool $member
     * @param  bool $optedOut
     * @return DocassistRunPolicy
     */
    private function policy($member = true, $optedOut = false)
    {
        $policy = $this->getMockBuilder(DocassistRunPolicy::class)
            ->onlyMethods(['isMember', 'hasOptedOut'])
            ->getMock();
        $policy->method('isMember')->willReturn($member);
        $policy->method('hasOptedOut')->willReturn($optedOut);
        return $policy;
    }
}
