<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * Writes the subject and description of a blocker issue (Agent runtime D-005): the signature, the class and the
 * issues it blocks, the description as HTML with every value escaped.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockerIssueText
{
    /**
     * The longest subject an issue takes.
     */
    private const SUBJECT_LENGTH = 255;

    private const SUBJECT_PREFIX = 'Agent blocker: ';

    /**
     * @param  string $signature
     * @return string
     */
    public function subject(string $signature): string
    {
        $subject = self::SUBJECT_PREFIX . $signature;
        if (mb_strlen($subject, 'UTF-8') <= self::SUBJECT_LENGTH) {
            return $subject;
        }

        return mb_substr($subject, 0, self::SUBJECT_LENGTH - 1, 'UTF-8') . '…';
    }

    /**
     * @param  string   $signature
     * @param  string   $class
     * @param  string[] $blockedIssues A label for each blocked issue, e.g. "agaia-12 Subject".
     * @return string
     */
    public function description(string $signature, string $class, array $blockedIssues): string
    {
        $html = '<p><strong>Agent blocker</strong>: agents are blocked on more than one issue by the same failure.'
            . ' When this issue is done, the blocked issues are retried.</p>'
            . '<p>Signature: <code>' . $this->e($signature) . '</code><br>Class: <code>' . $this->e($class)
            . '</code></p><p>Blocked issues:</p><ul>';
        foreach ($blockedIssues as $label) {
            $html .= '<li>' . $this->e((string) $label) . '</li>';
        }

        return $html . '</ul>';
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
