<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

/**
 * Markdown to plain text for the transform function `markdownToText`: a
 * defined subset, not CommonMark, by fixed rules the JavaScript library
 * repeats exactly (cases in `tests/fixtures/transform/text.json`). Each line
 * (split on `\n`) is handled on its own:
 *
 * 1. A heading marker (up to 3 spaces, 1 to 6 `#`, then spaces/tabs or the line's
 *    end) is removed; otherwise a list marker (`-`, `*`, `+`, or 1 to 9 digits
 *    and `.` or `)`, then spaces/tabs) is removed and its indentation kept.
 * 2. Inline code spans (`` `code` ``, one backtick each side) give their text
 *    as written; nothing inside them changes.
 * 3. Outside code spans, in this order: images `![alt](url)` give their alt
 *    text; links `[text](url)` give their text; `**strong**` and `__strong__`,
 *    then `*em*` and `_em_` give their text. Emphasis needs text that neither
 *    starts nor ends with a space or tab; a marker right after a backslash
 *    does not count (the backslash stays); `_` and `__` count only when no
 *    ASCII letter or digit (nor, for `_`, another `_`) touches them from
 *    outside, so snake_case and __init__x stay.
 *
 * Anything else (escapes, block quotes, tables, HTML) stays as written.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform\Functions
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class MarkdownText
{
    /**
     * The inline rules outside code spans, in order: pattern => replacement.
     */
    private const INLINE = [
        '/!\[([^\]]*)\]\([^)]*\)/u' => '$1',
        '/\[([^\]]*)\]\([^)]*\)/u' => '$1',
        '/(?<!\\\\)\*\*(?=[^ \t])(.+?)(?<=[^ \t\\\\])\*\*/u' => '$1',
        '/(?<![A-Za-z0-9\\\\])__(?=[^ \t])(.+?)(?<=[^ \t\\\\])__(?![A-Za-z0-9])/u' => '$1',
        '/(?<!\\\\)\*(?=[^ \t*])([^*]+?)(?<=[^ \t*\\\\])\*/u' => '$1',
        '/(?<![A-Za-z0-9_\\\\])_(?=[^ \t_])([^_]+?)(?<=[^ \t_\\\\])_(?![A-Za-z0-9_])/u' => '$1',
    ];

    /**
     * @param string $markdown
     * @return string|null The text, or null when a pattern failed (PCRE limit)
     */
    public static function toText(string $markdown): ?string
    {
        $lines = [];
        foreach (explode("\n", $markdown) as $line) {
            $text = self::line($line);
            if ($text === null) {
                return null;
            }
            $lines[] = $text;
        }

        return implode("\n", $lines);
    }

    /**
     * @param string $line
     * @return string|null The line's text, or null when a pattern failed
     */
    private static function line(string $line): ?string
    {
        $heading = preg_replace('/^ {0,3}#{1,6}(?:[ \t]+|$)/uD', '', $line, 1, $count);
        if ($heading === null) {
            return null;
        }
        $line = $count > 0 ? $heading : preg_replace('/^([ \t]*)(?:[-*+]|[0-9]{1,9}[.)])[ \t]+/u', '$1', $line, 1);
        $parts = $line === null ? false : preg_split('/`([^`]+)`/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return null;
        }
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = preg_replace(array_keys(self::INLINE), array_values(self::INLINE), $part);
                if ($parts[$index] === null) {
                    return null;
                }
            }
        }

        return implode('', $parts);
    }
}
