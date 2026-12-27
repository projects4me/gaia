<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * Writes the comment an escalated block leaves on its issue (Agent runtime D-004): why it was escalated, then each
 * block of the issue with the signature (class, signature, retries, outcome) and its events with their times, as
 * HTML with every value escaped.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RetryHistoryComment
{
    /**
     * @param  string  $why     Why the block was escalated.
     * @param  array[] $history AgentBlockRetries::history()
     * @return string HTML
     */
    public function write(string $why, array $history): string
    {
        $html = '<p><strong>Agent block escalated</strong>: ' . $this->e($why) . '. The retries so far:</p>';
        foreach ($history as $entry) {
            $block = $entry['block'];
            $outcome = $block['resolution'] !== null && $block['resolution'] !== '' ? $block['resolution'] : $block['status'];
            $html .= '<p>Since ' . $this->e($block['firstBlockedAt']) . ' UTC: class <code>' . $this->e($block['class'])
                . '</code>, signature <code>' . $this->e($block['signature']) . '</code>, '
                . (int) $block['retryCount'] . ' ' . ((int) $block['retryCount'] === 1 ? 'retry' : 'retries')
                . ', outcome <code>' . $this->e((string) $outcome) . '</code></p><ul>';
            foreach ($entry['events'] as $event) {
                $note = (string) ($event['note'] ?? '');
                $html .= '<li>' . $this->e($event['at']) . ' UTC: ' . $this->e($event['kind'])
                    . ($note !== '' ? ' (' . $this->e($note) . ')' : '') . '</li>';
            }
            $html .= '</ul>';
        }

        return $html;
    }

    /**
     * @param  string $text
     * @return string
     */
    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
