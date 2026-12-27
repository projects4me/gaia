<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\BlockSignature;
use PHPUnit\Framework\TestCase;

/**
 * Tests BlockSignature (Agent runtime D-002): two reports of the same failure normalise to the same signature.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockSignatureTest extends TestCase
{
    public function testTheSameFailureWithOtherPathsAndLinesHasOneSignature()
    {
        $signatures = new BlockSignature();
        $first = $signatures->normalise('PHPUnit failed: AgentTest::testSave at /home/a/.runs/issue-12/gaia/tests/AgentTest.php:41');
        $second = $signatures->normalise('PHPUnit failed: AgentTest::testSave at D:\\work\\gaia\\tests\\AgentTest.php:97');

        $this->assertSame('PHPUnit failed: AgentTest::testSave at <path>/AgentTest.php:<n>', $first);
        $this->assertSame($first, $second);
        $this->assertSame($signatures->hash($first), $signatures->hash($second));
        $this->assertSame(hash('sha256', $first), $signatures->hash($first));
    }

    public function testTheFirstErrorLineIsKept()
    {
        $log = "> ember test\n\nbuilding...\nError: Cannot find module 'ember-source'\nnpm ERR! code 1";

        $this->assertSame("Error: Cannot find module 'ember-source'", (new BlockSignature())->normalise($log));
        $this->assertSame('just words', (new BlockSignature())->normalise("\n  just   words \nmore"));
    }

    public function testTimesIdsTempNamesHexAndNumbersAreReplaced()
    {
        $signatures = new BlockSignature();

        $this->assertSame(
            'Error at <time> for <id> in <tmp> (commit <hex>, <hex>) after <n> tries',
            $signatures->normalise('Error at 2026-12-27T12:41:07.123Z for 3f2a1c9e-1b2c-4d5e-8f90-123456789abc in '
                . '/tmp/phpA1b2C3/run.log (commit 4d3e7573, 0xdeadbeef) after 3 tries')
        );
        $this->assertSame('failed in <tmp> at <time>', $signatures->normalise('failed in tmp.Xy12ab at 09:15:02'));
        $this->assertSame('sha256 mismatch on 5xx', $signatures->normalise('sha256 mismatch on 5xx'));
    }

    public function testItIsCutTo255Characters()
    {
        $this->assertSame(255, mb_strlen((new BlockSignature())->normalise('Error ' . str_repeat('é', 300))));
    }

    public function testNoTextHasNoSignature()
    {
        $signatures = new BlockSignature();

        $this->assertNull($signatures->normalise(null));
        $this->assertNull($signatures->normalise("  \n "));
        $this->assertNull($signatures->normalise(['not text']));
    }

    public function testTextThatIsNotUtf8StillHasASignature()
    {
        $signature = (new BlockSignature())->normalise("Error in /a/b/Foo.php line 12 \xff\xfe");

        $this->assertNotNull($signature);
        $this->assertStringStartsWith('Error in <path>/Foo.php line <n>', $signature);
    }
}
