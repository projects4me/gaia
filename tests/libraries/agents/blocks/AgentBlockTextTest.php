<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockText;
use PHPUnit\Framework\TestCase;

/**
 * Tests AgentBlockText (Agent runtime D-001): how a reported signature, reason, detail and note are stored.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentBlockTextTest extends TestCase
{
    public function testTheSignatureIsTrimmedAndCut()
    {
        $text = new AgentBlockText();

        $this->assertSame('db down', $text->signature("  db down \n"));
        $this->assertSame(255, mb_strlen($text->signature(str_repeat('é', 300))));
        $this->assertNull($text->signature('   '));
        $this->assertNull($text->signature(['not text']));
    }

    public function testTheHashIsTheSha256OfTheSignature()
    {
        $hash = (new AgentBlockText())->signatureHash('db down');

        $this->assertSame(hash('sha256', 'db down'), $hash);
        $this->assertSame(64, strlen($hash));
    }

    public function testTheDetailKeepsItsLast8KbWithCredentialsMasked()
    {
        $text = new AgentBlockText();
        $log = str_repeat('a', 10000) . "\nAuthorization: Bearer abc.def.ghi\nthe end";

        $detail = $text->detail($log);

        $this->assertLessThanOrEqual(AgentBlockText::DETAIL_MAX_BYTES, strlen($detail));
        $this->assertStringEndsWith('the end', $detail);
        $this->assertStringNotContainsString('abc.def.ghi', $detail);
        $this->assertNull($text->detail(''));
    }

    public function testTheDetailTailNeverStartsInsideACharacter()
    {
        $detail = (new AgentBlockText())->detail(str_repeat('é', 5000));

        $this->assertTrue(mb_check_encoding($detail, 'UTF-8'));
        $this->assertLessThanOrEqual(AgentBlockText::DETAIL_MAX_BYTES, strlen($detail));
    }

    public function testTheReasonAndNoteAreCut()
    {
        $text = new AgentBlockText();

        $this->assertSame(255, mb_strlen($text->reason(str_repeat('r', 400))));
        $this->assertSame(2000, mb_strlen($text->note(str_repeat('n', 3000))));
        $this->assertNull($text->note(null));
    }
}
