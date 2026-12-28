<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

/**
 * Atlassian Document Format, the rich-text JSON Jira's REST v3 takes for descriptions and comments. Only the plain
 * text subset is built: blank lines separate paragraphs and a single line break inside one is a hard break. Reading
 * goes the other way, flattening a document to its text.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class JiraAdf
{
    /**
     * @param string $text Plain text
     * @return array An ADF document (an empty one has no content)
     */
    public static function fromText(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\R{2,}/', trim(str_replace("\0", '', $text))) ?: [] as $block) {
            $content = [];
            foreach (preg_split('/\R/', $block) ?: [] as $line) {
                if ($content !== []) {
                    $content[] = ['type' => 'hardBreak'];
                }
                if ($line !== '') {
                    $content[] = ['type' => 'text', 'text' => $line];
                }
            }
            if ($content !== []) {
                $paragraphs[] = ['type' => 'paragraph', 'content' => $content];
            }
        }

        return ['type' => 'doc', 'version' => 1, 'content' => $paragraphs];
    }

    /**
     * @param mixed $document An ADF document, or null
     * @return string Its text, paragraphs separated by a blank line
     */
    public static function toText($document): string
    {
        if (!is_array($document)) {
            return '';
        }
        $blocks = [];
        foreach ((array) ($document['content'] ?? []) as $node) {
            $blocks[] = self::nodeText($node);
        }

        return trim(implode("\n\n", array_filter($blocks, function ($block) {
            return $block !== '';
        })));
    }

    private static function nodeText($node): string
    {
        if (!is_array($node)) {
            return '';
        }
        if (($node['type'] ?? null) === 'hardBreak') {
            return "\n";
        }
        if (isset($node['text']) && is_string($node['text'])) {
            return $node['text'];
        }
        $text = '';
        foreach ((array) ($node['content'] ?? []) as $child) {
            $text .= self::nodeText($child);
        }

        return $text;
    }
}
