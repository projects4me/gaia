<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

use Gaia\Libraries\Transform\Decimal;
use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;
use Gaia\Libraries\Transform\TransformError;

/**
 * The String group of the transform catalog (Transform doc §4, §6, PP-011).
 * Lengths and positions are Unicode code points, never bytes or UTF-16 code
 * units; case mapping is the locale-independent Unicode default (full)
 * mapping; there are no regular expressions. The JavaScript library must give
 * the same results: the rules are fixed by the cases in
 * `tests/fixtures/transform/strings.json`.
 *
 * - concat(string|number...): the arguments joined; null arguments are skipped,
 *   numbers are written as their digits.
 * - upper, lower, trim: trim removes the JavaScript white space set (TRIMMED).
 * - substring(text, start, length?): start and length are code points, not negative.
 * - length(text): code points.
 * - replace(text, search, replacement): literal, every occurrence; an empty search changes nothing.
 * - split(text, separator): an empty separator splits into code points.
 * - join(list, separator): items are strings or numbers; null items are empty.
 * - startsWith, endsWith, contains: an empty needle is always found.
 * - padStart(text, length, pad = " "): the pad repeats and is cut in code points.
 * - truncate(text, length, suffix = ""): longer text keeps length minus the
 *   suffix's length code points, then the suffix.
 * - slugify(text): ASCII letters lower-cased and digits kept, every run of
 *   anything else becomes one `-`, no `-` at either end.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform\Functions
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class StringFunctions implements FunctionGroup
{
    /**
     * The white space `trim` removes: ECMAScript WhiteSpace and LineTerminator.
     */
    private const TRIMMED = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}'
        . '\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /**
     * @return string
     */
    public function name(): string
    {
        return 'strings';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        return [
            new FunctionDefinition(
                'concat',
                ['string|number'],
                'string',
                FunctionDefinition::NULL_HANDLE,
                1,
                fn (FunctionCall $call) => self::concat($call),
                true,
                1
            ),
            self::define('upper', ['string'], 'string', fn (FunctionCall $call) => mb_strtoupper($call->value(0), 'UTF-8')),
            self::define('lower', ['string'], 'string', fn (FunctionCall $call) => mb_strtolower($call->value(0), 'UTF-8')),
            self::define('trim', ['string'], 'string', fn (FunctionCall $call) => self::trim($call->value(0))),
            self::define('substring', ['string', 'integer', 'integer'], 'string', self::substring(...), 1, 2),
            self::define('length', ['string'], 'integer', fn (FunctionCall $call) => mb_strlen($call->value(0), 'UTF-8')),
            self::define('replace', ['string', 'string', 'string'], 'string', self::replace(...), 2),
            self::define('split', ['string', 'string'], 'list', self::split(...), 2),
            self::define('join', ['list', 'string'], 'string', self::join(...), 2),
            self::define('startsWith', ['string', 'string'], 'boolean', fn (FunctionCall $c) => str_starts_with(...$c->values())),
            self::define('endsWith', ['string', 'string'], 'boolean', fn (FunctionCall $c) => str_ends_with(...$c->values())),
            self::define('contains', ['string', 'string'], 'boolean', fn (FunctionCall $c) => str_contains(...$c->values())),
            self::define('padStart', ['string', 'integer', 'string'], 'string', self::padStart(...), 1, 2),
            self::define('truncate', ['string', 'integer', 'string'], 'string', self::truncate(...), 1, 2),
            self::define('slugify', ['string'], 'string', fn (FunctionCall $call) => self::slugify($call->value(0))),
        ];
    }

    /**
     * A function whose null arguments give null without calling it.
     *
     * @param string   $name
     * @param string[] $params
     * @param string   $returns
     * @param callable $implementation callable(FunctionCall $call): mixed
     * @param int      $weight
     * @param int|null $minArgs
     * @return FunctionDefinition
     */
    private static function define(
        string $name,
        array $params,
        string $returns,
        callable $implementation,
        int $weight = 1,
        ?int $minArgs = null
    ): FunctionDefinition {
        return new FunctionDefinition(
            $name,
            $params,
            $returns,
            FunctionDefinition::NULL_PROPAGATE,
            $weight,
            $implementation,
            false,
            $minArgs
        );
    }

    /**
     * A string or number as text; null as the empty string.
     *
     * @param mixed $value A string, integer, Decimal or null
     * @return string
     */
    private static function text($value): string
    {
        if ($value instanceof Decimal) {
            return $value->digits();
        }

        return (string) $value;
    }

    /**
     * @param FunctionCall $call
     * @return string
     */
    private static function concat(FunctionCall $call): string
    {
        $text = '';
        foreach ($call->values() as $value) {
            $text .= self::text($value);
        }

        return $text;
    }

    /**
     * @param string $text
     * @return string
     */
    private static function trim(string $text): string
    {
        $start = preg_replace('/^[' . self::TRIMMED . ']++/u', '', $text);
        $characters = mb_str_split($start, 1, 'UTF-8');
        $end = count($characters);
        while ($end > 0 && preg_match('/^[' . self::TRIMMED . ']$/u', $characters[$end - 1]) === 1) {
            $end--;
        }

        return implode('', array_slice($characters, 0, $end));
    }

    /**
     * @param FunctionCall $call
     * @return string
     * @throws TransformError When start or length is negative
     */
    private static function substring(FunctionCall $call): string
    {
        $start = self::notNegative($call, 1);
        $length = $call->count() > 2 ? self::notNegative($call, 2) : null;

        return mb_substr($call->value(0), $start, $length, 'UTF-8');
    }

    /**
     * @param FunctionCall $call
     * @return string
     * @throws TransformError When the result would pass the output limit
     */
    private static function replace(FunctionCall $call): string
    {
        [$text, $search, $replacement] = $call->values();
        if ($search === '') {
            return $text;
        }
        $bytes = strlen($text) + substr_count($text, $search) * (strlen($replacement) - strlen($search));
        self::checkBytes($call, $bytes);

        return str_replace($search, $replacement, $text);
    }

    /**
     * @param FunctionCall $call
     * @return string[]
     * @throws TransformError When the result would pass the list length limit
     */
    private static function split(FunctionCall $call): array
    {
        [$text, $separator] = $call->values();
        $count = $separator === '' ? mb_strlen($text, 'UTF-8') : substr_count($text, $separator) + 1;
        if ($count > $call->limits()->maxListLength()) {
            throw $call->error(
                TransformError::LIMIT_EXCEEDED,
                sprintf('The list has more than %d items', $call->limits()->maxListLength())
            );
        }
        $call->charge($count);

        return $separator === '' ? mb_str_split($text, 1, 'UTF-8') : explode($separator, $text);
    }

    /**
     * @param FunctionCall $call
     * @return string
     * @throws TransformError When an item is not a string or number, or the result passes the output limit
     */
    private static function join(FunctionCall $call): string
    {
        [$items, $separator] = $call->values();
        $texts = [];
        $bytes = 0;
        foreach ($items as $index => $item) {
            if ($item !== null && !is_string($item) && !is_int($item) && !$item instanceof Decimal) {
                throw $call->error(
                    TransformError::TYPE_MISMATCH,
                    sprintf('Item %d of the list is not a string or number', $index + 1),
                    0
                );
            }
            $texts[] = self::text($item);
            $bytes += strlen(end($texts)) + ($index > 0 ? strlen($separator) : 0);
            self::checkBytes($call, $bytes);
        }
        $call->charge(count($texts));

        return implode($separator, $texts);
    }

    /**
     * @param FunctionCall $call
     * @return string
     * @throws TransformError When the length is negative or the result would pass the output limit
     */
    private static function padStart(FunctionCall $call): string
    {
        $text = $call->value(0);
        $target = self::notNegative($call, 1);
        $pad = $call->count() > 2 ? $call->value(2) : ' ';
        $missing = $target - mb_strlen($text, 'UTF-8');
        if ($missing <= 0 || $pad === '') {
            return $text;
        }
        $padLength = mb_strlen($pad, 'UTF-8');
        self::checkBytes($call, strlen($text) + intdiv($missing, $padLength) * strlen($pad) + strlen($pad));
        $repeated = str_repeat($pad, intdiv($missing, $padLength) + 1);

        return mb_substr($repeated, 0, $missing, 'UTF-8') . $text;
    }

    /**
     * @param FunctionCall $call
     * @return string
     * @throws TransformError When the length is negative
     */
    private static function truncate(FunctionCall $call): string
    {
        $text = $call->value(0);
        $length = self::notNegative($call, 1);
        $suffix = $call->count() > 2 ? $call->value(2) : '';
        if (mb_strlen($text, 'UTF-8') <= $length) {
            return $text;
        }
        $kept = max(0, $length - mb_strlen($suffix, 'UTF-8'));

        return mb_substr($text, 0, $kept, 'UTF-8') . $suffix;
    }

    /**
     * @param string $text
     * @return string
     */
    private static function slugify(string $text): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($text));

        return trim($slug, '-');
    }

    /**
     * @param FunctionCall $call
     * @param int          $index
     * @return int The argument, an integer that is not negative
     * @throws TransformError
     */
    private static function notNegative(FunctionCall $call, int $index): int
    {
        $value = $call->value($index);
        if ($value < 0) {
            throw $call->error(TransformError::INVALID_ARGUMENT, 'The value must not be negative', $index);
        }

        return $value;
    }

    /**
     * Refuse a result before building it when it would pass the output limit.
     *
     * @param FunctionCall $call
     * @param int          $bytes The result's size
     * @return void
     * @throws TransformError
     */
    private static function checkBytes(FunctionCall $call, int $bytes): void
    {
        if ($bytes > $call->limits()->maxOutputBytes()) {
            throw $call->error(
                TransformError::LIMIT_EXCEEDED,
                sprintf('The string is longer than %d bytes', $call->limits()->maxOutputBytes())
            );
        }
    }
}
