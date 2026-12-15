<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

/**
 * HTML to plain text for the transform function `stripHtml`, by fixed rules
 * the JavaScript library repeats exactly (cases in
 * `tests/fixtures/transform/text.json`), in this order:
 *
 * 1. Comments `<!-- ... -->` are removed; one left open runs to the end.
 * 2. `script` and `style` elements are removed with their contents (tag names
 *    in any case); one left open runs to the end.
 * 3. Tags are removed: `<` followed by an ASCII letter, `/`, `!` or `?`, up to
 *    the next `>`. A `<` that starts no tag, or a tag with no `>`, stays.
 * 4. Entities are decoded once: `&amp;` `&lt;` `&gt;` `&quot;` `&#39;`
 *    `&nbsp;` (to U+00A0), and numeric `&#NNN;` / `&#xHH;` of a Unicode scalar
 *    value; anything else stays as written.
 *
 * White space is kept as it is.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform\Functions
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class HtmlText
{
    /**
     * The named entities decoded.
     */
    private const NAMED = [
        'amp' => '&',
        'lt' => '<',
        'gt' => '>',
        'quot' => '"',
        'nbsp' => "\u{00A0}",
    ];

    /**
     * @param string $html
     * @return string|null The text, or null when a pattern failed (PCRE limit)
     */
    public static function toText(string $html): ?string
    {
        $text = preg_replace('/<!--.*?(?:-->|\z)/su', '', $html);
        $text = $text === null ? null : preg_replace('/<(script|style)(?![A-Za-z0-9])[^>]*+>.*?(?:<\/\1\s*>|\z)/siu', '', $text);
        $text = $text === null ? null : preg_replace('/<[A-Za-z\/!?][^>]*+>/u', '', $text);
        if ($text === null) {
            return null;
        }

        return preg_replace_callback(
            '/&(?:(amp|lt|gt|quot|nbsp)|#([0-9]{1,7})|#[xX]([0-9A-Fa-f]{1,6}));/u',
            fn (array $match) => self::decode($match),
            $text
        );
    }

    /**
     * @param array $match The entity, its name, decimal or hex digits
     * @return string The character, or the entity as written when it names none
     */
    private static function decode(array $match): string
    {
        if (($match[1] ?? '') !== '') {
            return self::NAMED[$match[1]];
        }
        $codePoint = ($match[2] ?? '') !== '' ? (int) $match[2] : hexdec($match[3]);
        if ($codePoint === 0 || $codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
            return $match[0];
        }

        return mb_chr($codePoint, 'UTF-8');
    }
}
