<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

/**
 * The normalised signature of a block (Agent runtime D-002), so two reports of the same failure match as one block
 * whatever checkout, run or line they came from. From the reported text it takes the first line that reads as an
 * error (else the first line with text), replaces timestamps (`<time>`), UUIDs (`<id>`), temporary files and names
 * (`<tmp>`), the folders of a path (`<path>/` before the file name), hex ids (`<hex>`) and numbers (`<n>`), collapses
 * white space and cuts the result to 255 characters (AgentBlockText). The hash is its SHA-256.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockSignature
{
    /**
     * A line that reads as an error.
     */
    private const ERROR_LINE = '~\b(error|exception|fatal|fail(s|ed|ure|ing)?|refused|denied|timed out|timeout|cannot'
        . '|can\'t|could not|not found|no such|killed|panic|abort(ed)?|traceback)\b~i';

    /**
     * Replacements in order: each runs on the result of the one before.
     */
    private const REPLACEMENTS = [
        // ISO dates with an optional time and zone, then bare clock times
        '~\b\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:[.,]\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?\b~i' => '<time>',
        '~\b\d{1,2}:\d{2}:\d{2}(?:[.,]\d+)?\b~' => '<time>',
        '~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i' => '<id>',
        // temporary folders with what follows, then temporary names (tmp.Xy12ab, phpA1b2C3)
        '~(?:[a-z]:)?[\\\\/](?:tmp|temp|var[\\\\/]tmp)[\\\\/][^\s\'"`)\]]*~i' => '<tmp>',
        '~\btmp[._-][\w.-]+~i' => '<tmp>',
        '~\b(?:tmp|php)(?=[a-z0-9_]*\d)[a-z0-9_]{6,}\b~i' => '<tmp>',
        // a path keeps only its file name
        '~(?<![\w<>/\\\\.-])(?:[a-z]:)?[\\\\/]?(?:[\w.@+\~-]+[\\\\/])+([\w.@+\~-]+)~i' => '<path>/$1',
        '~\b0x[0-9a-f]+\b~i' => '<hex>',
        '~\b(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])[0-9a-f]{7,}\b~i' => '<hex>',
        '~\b\d+(?:\.\d+)*\b~' => '<n>',
        '~\s+~u' => ' ',
    ];

    /**
     * @var AgentBlockText
     */
    private $text;

    /**
     * @param AgentBlockText|null $text
     */
    public function __construct(?AgentBlockText $text = null)
    {
        $this->text = $text ?? new AgentBlockText();
    }

    /**
     * @param  mixed $reported The reported signature or log text.
     * @return string|null null when there is no text
     */
    public function normalise($reported): ?string
    {
        if (!is_scalar($reported)) {
            return null;
        }
        $line = $this->errorLine((string) $reported);
        if ($line === null) {
            return null;
        }
        $normalised = $line;
        foreach (self::REPLACEMENTS as $pattern => $replacement) {
            // a step PCRE cannot run (bad UTF-8, backtrack limit) is skipped rather than losing the line
            $normalised = preg_replace($pattern, $replacement, $normalised) ?? $normalised;
        }

        return $this->text->signature($normalised);
    }

    /**
     * @param  string $signature A normalised signature.
     * @return string 64 hex characters
     */
    public function hash(string $signature): string
    {
        return $this->text->signatureHash($signature);
    }

    /**
     * The first line that reads as an error, else the first line with text.
     *
     * @param  string $text
     * @return string|null
     */
    private function errorLine(string $text): ?string
    {
        $first = null;
        foreach (preg_split('~\R~u', $text) ?: preg_split('~\R~', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match(self::ERROR_LINE, $line) === 1) {
                return $line;
            }
            $first = $first ?? $line;
        }

        return $first;
    }
}
