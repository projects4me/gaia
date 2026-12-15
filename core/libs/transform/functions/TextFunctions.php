<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform\Functions;

use Gaia\Libraries\Transform\FunctionCall;
use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\FunctionGroup;
use Gaia\Libraries\Transform\TransformError;

/**
 * The Text group of the transform catalog (Transform doc §4): rich text to
 * plain text. The rules are HtmlText's and MarkdownText's; a null argument
 * gives null.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform\Functions
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TextFunctions implements FunctionGroup
{
    /**
     * @return string
     */
    public function name(): string
    {
        return 'text';
    }

    /**
     * @return FunctionDefinition[]
     */
    public function definitions(): array
    {
        return [
            new FunctionDefinition(
                'stripHtml',
                ['string'],
                'string',
                FunctionDefinition::NULL_PROPAGATE,
                3,
                fn (FunctionCall $call) => self::checked($call, HtmlText::toText($call->value(0)))
            ),
            new FunctionDefinition(
                'markdownToText',
                ['string'],
                'string',
                FunctionDefinition::NULL_PROPAGATE,
                3,
                fn (FunctionCall $call) => self::checked($call, MarkdownText::toText($call->value(0)))
            ),
        ];
    }

    /**
     * A helper's text, or limit_exceeded when its patterns hit the PCRE limits.
     *
     * @param FunctionCall $call
     * @param string|null  $text
     * @return string
     * @throws TransformError
     */
    private static function checked(FunctionCall $call, ?string $text): string
    {
        if ($text === null) {
            throw $call->error(TransformError::LIMIT_EXCEEDED, 'The text is too complex to convert');
        }

        return $text;
    }
}
