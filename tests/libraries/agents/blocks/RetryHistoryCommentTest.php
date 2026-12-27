<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\RetryHistoryComment;
use PHPUnit\Framework\TestCase;

/**
 * The comment an escalated block leaves on its issue: why, and the full retry history (Agent runtime D-004).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetryHistoryCommentTest extends TestCase
{
    public function testTheCommentHasTheTimesClassesSignaturesAndOutcomesOfEveryRetry()
    {
        $html = (new RetryHistoryComment())->write('3 of 3 retries were made', [
            [
                'block' => [
                    'class' => 'contention',
                    'signature' => 'tree changed',
                    'status' => 'resolved',
                    'resolution' => 'retried_ok',
                    'retryCount' => 1,
                    'firstBlockedAt' => '2027-01-01 09:00:00',
                ],
                'events' => [
                    ['at' => '2027-01-01 09:00:00', 'kind' => 'blocked', 'note' => 'suite_timeout'],
                    ['at' => '2027-01-01 09:15:00', 'kind' => 'retried', 'note' => null],
                    ['at' => '2027-01-01 09:40:00', 'kind' => 'resolved', 'note' => 'retried_ok'],
                ],
            ],
            [
                'block' => [
                    'class' => 'contention',
                    'signature' => 'tree changed',
                    'status' => 'escalated',
                    'resolution' => null,
                    'retryCount' => 2,
                    'firstBlockedAt' => '2027-01-01 10:00:00',
                ],
                'events' => [
                    ['at' => '2027-01-01 10:00:00', 'kind' => 'blocked', 'note' => '<script>x</script>'],
                    ['at' => '2027-01-01 10:45:00', 'kind' => 'escalated', 'note' => null],
                ],
            ],
        ]);

        $this->assertStringContainsString('<strong>Agent block escalated</strong>: 3 of 3 retries were made.', $html);
        $this->assertStringContainsString('Since 2027-01-01 09:00:00 UTC: class <code>contention</code>, signature <code>tree changed</code>, 1 retry, outcome <code>retried_ok</code>', $html);
        $this->assertStringContainsString('2 retries, outcome <code>escalated</code>', $html);
        $this->assertStringContainsString('<li>2027-01-01 09:15:00 UTC: retried</li>', $html);
        $this->assertStringContainsString('<li>2027-01-01 09:00:00 UTC: blocked (suite_timeout)</li>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }
}
