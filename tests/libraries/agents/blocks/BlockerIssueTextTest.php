<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockerIssueText;
use PHPUnit\Framework\TestCase;

/**
 * The subject and description of a blocker issue (Agent runtime D-005).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerIssueTextTest extends TestCase
{
    public function testTheSubjectNamesTheSignature()
    {
        $this->assertSame('Agent blocker: dev tests fail', (new BlockerIssueText())->subject('dev tests fail'));
    }

    public function testALongSubjectIsCutToTheIssueSubjectLength()
    {
        $subject = (new BlockerIssueText())->subject(str_repeat('x', 400));

        $this->assertSame(255, mb_strlen($subject, 'UTF-8'));
        $this->assertStringEndsWith('…', $subject);
    }

    public function testTheDescriptionHasTheSignatureClassAndBlockedIssuesEscaped()
    {
        $html = (new BlockerIssueText())->description('<b>fail</b>', 'broken', ['agaia-1 First', 'agaia-2 Second & more']);

        $this->assertStringContainsString('<code>&lt;b&gt;fail&lt;/b&gt;</code>', $html);
        $this->assertStringContainsString('<code>broken</code>', $html);
        $this->assertStringContainsString('<li>agaia-1 First</li>', $html);
        $this->assertStringContainsString('<li>agaia-2 Second &amp; more</li>', $html);
    }
}
