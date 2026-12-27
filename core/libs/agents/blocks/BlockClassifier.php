<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Agents\Blocks\AgentBlockVocabulary as V;

/**
 * Gives a reported block its class (Agent runtime D-002) from the ordered rules in config/agentblocks.php: a reason
 * that is one of a rule's structured reasons picks that rule first; otherwise the first rule with a pattern found in
 * the reason, the signature or the detail wins; no match is `other`. A rule whose class is not a block class, or a
 * pattern that does not compile, is skipped.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockClassifier
{
    public const OTHER = 'other';

    /**
     * @var array[] each ['name' => string, 'class' => string, 'reasons' => string[], 'patterns' => string[]]
     */
    private $rules;

    /**
     * @param array $rules The `agentBlocks.rules` entry of the settings.
     */
    public function __construct(array $rules)
    {
        $this->rules = $this->usable($rules);
    }

    /**
     * The classifier with the rules of config/agentblocks.php.
     *
     * @return BlockClassifier
     */
    public static function fromConfig(): BlockClassifier
    {
        $di = \Phalcon\Di\Di::getDefault();
        $blocks = $di !== null && $di->has('config') ? $di->get('config')->get('agentBlocks') : null;
        $rules = $blocks !== null ? $blocks->get('rules') : null;
        if (is_object($rules) && method_exists($rules, 'toArray')) {
            $rules = $rules->toArray();
        }

        return new self(is_array($rules) ? $rules : []);
    }

    /**
     * @param  string|null $reason    The runtime's reason (a structured hand-back reason or words).
     * @param  string|null $signature The reported signature.
     * @param  string|null $detail    The log tail.
     * @return string One of AgentBlockVocabulary::CLASSES.
     */
    public function classify(?string $reason, ?string $signature, ?string $detail): string
    {
        $rule = $this->match($reason, $signature, $detail);

        return $rule === null ? self::OTHER : $rule['class'];
    }

    /**
     * The name of the rule that matched (for tests and logs), or null when none did.
     *
     * @param  string|null $reason
     * @param  string|null $signature
     * @param  string|null $detail
     * @return string|null
     */
    public function ruleName(?string $reason, ?string $signature, ?string $detail): ?string
    {
        $rule = $this->match($reason, $signature, $detail);

        return $rule === null ? null : $rule['name'];
    }

    /**
     * @param  string|null $reason
     * @param  string|null $signature
     * @param  string|null $detail
     * @return array|null
     */
    private function match(?string $reason, ?string $signature, ?string $detail): ?array
    {
        $structured = strtolower(trim((string) $reason));
        foreach ($this->rules as $rule) {
            if ($structured !== '' && in_array($structured, $rule['reasons'], true)) {
                return $rule;
            }
        }
        $text = implode("\n", [(string) $reason, (string) $signature, (string) $detail]);
        foreach ($this->rules as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (@preg_match($pattern, $text) === 1) {
                    return $rule;
                }
            }
        }

        return null;
    }

    /**
     * The rules with a block class, their reasons lower-cased and their patterns compiled to PCRE.
     *
     * @param  array $rules
     * @return array[]
     */
    private function usable(array $rules): array
    {
        $usable = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !in_array($rule['class'] ?? null, V::CLASSES, true)) {
                continue;
            }
            $patterns = [];
            foreach ((array) ($rule['patterns'] ?? []) as $body) {
                $pattern = '~' . str_replace('~', '\~', (string) $body) . '~imu';
                if (@preg_match($pattern, '') !== false) {
                    $patterns[] = $pattern;
                }
            }
            $usable[] = [
                'name' => (string) ($rule['name'] ?? $rule['class']),
                'class' => $rule['class'],
                'reasons' => array_map(function ($reason) {
                    return strtolower(trim((string) $reason));
                }, (array) ($rule['reasons'] ?? [])),
                'patterns' => $patterns,
            ];
        }

        return $usable;
    }
}
